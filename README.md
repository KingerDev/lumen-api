# Lumen API

Laravel 13 backend pre denníkovú appku [Lumen](../../react-native-projects/lumen).
Drží zápisky, šablóny a metadáta médií; samotné fotky a videá žijú v Cloudflare R2.

## Prečo takto

Fotky nikdy neprechádzajú cez PHP. Server iba podpíše URL a appka nahráva
priamo do R2:

```
1. appka   →  POST /api/media/presign  { mime }
2. Laravel →  Storage::disk('r2')->temporaryUploadUrl(...)   →  { url, key, headers }
3. appka   →  PUT <url> + bajty                              →  R2
4. appka   →  POST /api/media  { key, entryId, width, height }
5. Laravel →  overí, že objekt v R2 existuje, a uloží riadok
```

Vďaka tomu nerieši `upload_max_filesize` ani timeouty, VPS neplatí za prenos
a R2 nemá egress poplatky. Kľúče k bucketu neopustia server.

## Endpointy

| Metóda | Cesta | Popis |
|---|---|---|
| `POST` | `/api/login` | e-mail + heslo → Sanctum token |
| `GET` | `/api/me` | kto som |
| `POST` | `/api/logout` | zruší token tohto zariadenia |
| `GET` | `/api/sync?since=` | všetko zmenené od času (vrátane zmazaní) |
| `POST` | `/api/sync` | dávkový zápis lokálnych zmien |
| `GET` | `/api/entries` | zoznam; `search`, `from`, `to`, `per_page` |
| `POST/PATCH/DELETE` | `/api/entries/{id}` | CRUD |
| `GET/POST/PATCH/DELETE` | `/api/templates` | šablóny |
| `POST` | `/api/media/presign` | podpísaná URL na upload |
| `POST` | `/api/media` | potvrdenie uploadu |
| `POST` | `/api/media/urls` | dávka čerstvých URL na čítanie |
| `DELETE` | `/api/media/{id}` | zmaže objekt aj riadok |
| `GET` | `/api/ai` | AI spoločník: otázky, insighty, profil |
| `PUT` | `/api/ai/profile` | ručná úprava profilu (nová verzia) |
| `GET` | `/api/ai/years` | ročné súhrny a ich stav |
| `POST` | `/api/ai/years/{rok}` | vyžiada súhrn skončeného roka (alebo zopakuje zlyhaný krok) |
| `PUT` | `/api/ai/years/{rok}/answers` | odpovede na otázky, potom sa píše rozbor |
| `PUT` | `/api/ai/years/{rok}/capsule` | odkaz do budúceho súhrnu, do 1. 1. zapečatený |
| `GET` | `/api/health?from=&to=` | uložené denné súhrny z Apple Health, od najstaršieho |
| `POST` | `/api/health` | denné súhrny z Apple Health (len s AI spoločníkom) |

Registračný endpoint zámerne neexistuje — účet sa vyrába cez artisan.

## Synchronizácia

Appka je local-first: píše sa offline, server je zdieľaná kópia. Konflikty sa
riešia last-write-wins podľa `updated_at`. Pri jednom používateľovi na jednom či
dvoch zariadeniach je súbežná úprava toho istého zápisku taká zriedkavá, že
čokoľvek zložitejšie by stálo viac, než ušetrí.

Mazanie je soft delete a `GET /api/sync` vracia aj zmazané riadky s `deletedAt` —
inak by sa zmazanie na druhé zariadenie nikdy nedostalo.

## Čas

`entry_date` drží pravý UTC okamih, `entry_utc_offset` posun v minútach, pri
ktorom zápisok vznikol. Bez toho druhého sa nedá zrekonštruovať hodina na
hodinách — zápisok napísaný o 21:30 v Bratislave musí čítať 21:30 aj po
prílete do iného pásma. API preto vracia dátum v pôvodnom offsete.

## Lokálne spustenie

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite      # lokálne stačí SQLite
php artisan migrate
php artisan lumen:user              # vytvorí účet + naseeduje šablóny
php artisan serve
```

## Import z Day One

Spúšťaj na serveri, nie z telefónu — export má ~1,9 GB v 751 súboroch.

```bash
php artisan lumen:import-dayone /srv/import --email=ja@example.sk
```

kde `/srv/import` obsahuje `Journal.csv`, `photos/` a `videos/` z rozbaleného
exportu. Voľby: `--skip-media` (len texty), `--dry-run`, `--template=`.

Príkaz je idempotentný — zápisky sa kľúčujú na Day One `uuid`, médiá na `md5`,
takže prerušený beh sa dá spustiť znova a nadviaže tam, kde skončil.

Overené na reálnom exporte: 939 zápiskov, z toho 929 rozdelených do sekcií
podľa šablóny, 906 s polohou, 893 s počasím.

## AI spoločník

Každú noc (04:00 Europe/Bratislava) `lumen:ai-day` prečíta včerajší zápisok
spolu s profilom autora a poznámkami z posledných 14 dní a uloží krátku poznámku,
1–3 otázky na ďalší deň a občas insight. V nedeľu o 05:00 `lumen:ai-week`
z poznámok za týždeň prepíše profil. Profil je append-only (`ai_profiles`),
takže každú verziu, aj ručnú úpravu z appky, sa dá vrátiť.

Kľúč je len na serveri, appka si berie výsledok cez `GET /api/ai` a profil
upravuje cez `PUT /api/ai/profile`. Zapnuté je to iba pre účty v `AI_USER_EMAILS`. Appka môže posielať aj denné súhrny z Apple Health (spánok, kroky, tréningy, pokojový tep, HRV) — nočný beh ich dostane spolu so zápiskom (tabuľka `health_days`).

### Ročný súhrn

Appka si ho vyžiada po skončení roka. Ide na dva kroky (`App\Services\Ai\YearReview`):
model prečíta celý rok a položí asi 5 otázok, a keď na ne používateľ odpovie (alebo
ich preskočí), prečíta rok znova a napíše rozbor. HTTP požiadavka krok len zaradí
(`ai_years.status`), spúšťa ho `lumen:ai-year` zo schedulera každú minútu. Počty
ráta server, dni a citát z odpovede modelu sa pred uložením overia oproti zápiskom.
Zlyhaný krok sa zopakuje raz, potom čaká na ťuknutie v appke.

Zapnutie:

1. V Coolify nastav `ANTHROPIC_API_KEY` a `AI_USER_EMAILS` (pozri `.env.example`).
2. V Coolify → Scheduled Tasks pridaj `php artisan schedule:run` s frekvenciou `* * * * *`.
   Bez neho sa nočné behy nespustia.
3. Nahraj úvodný profil: v appke Nastavenia → AI spoločník → Vložiť profil,
   alebo `cat profil.md | php artisan lumen:ai-seed --email=…`.
4. Skúšobný beh na konkrétny deň: `php artisan lumen:ai-day --date=2026-12-07`.

## Nasadenie na Coolify

1. **Postgres** ako resource v tom istom projekte. `DB_HOST` je názov tej
   služby vo vnútornej sieti, nie `localhost`.
2. **Application** z tohto repa, build pack **Dockerfile** (base directory je koreň).
3. Premenné z `.env.example` do **Environment Variables** — vrátane `APP_KEY`
   (`php artisan key:generate --show`) a R2 kľúčov. Coolify ich drží zašifrované.
4. Port **8080**, doménu a Let's Encrypt rieši Coolify.
5. Po prvom deployi raz: `php artisan lumen:user`.

Migrácie beží image sám (`AUTORUN_LARAVEL_MIGRATION=true`).

### R2 — na čom sa dá stroskotať

Kľúče berú oba prefixy — `R2_*` má prednosť, `AWS_*` funguje ako záloha:

```env
R2_ACCESS_KEY_ID=          # alebo AWS_ACCESS_KEY_ID
R2_SECRET_ACCESS_KEY=      # alebo AWS_SECRET_ACCESS_KEY
R2_BUCKET=lumen-media      # alebo AWS_BUCKET
R2_ENDPOINT=https://<ACCOUNT_ID>.r2.cloudflarestorage.com   # alebo AWS_ENDPOINT
```

**Región a path-style ale `AWS_*` zámerne neberú.** Stock Laravel `.env` obsahuje
`AWS_DEFAULT_REGION=us-east-1` a `AWS_USE_PATH_STYLE_ENDPOINT=false` — presne tie
dve hodnoty, ktoré R2 rozbijú, hoci konfigurácia vyzerá úplná. Sú natvrdo
`auto` a `true` v `config/filesystems.php`, prepíšeš ich len cez `R2_REGION`
a `R2_USE_PATH_STYLE_ENDPOINT`.

### Databáza — pozor na SQLite

Laravel 11+ padá pri chýbajúcom `DB_CONNECTION` defaultne na SQLite. V kontajneri
to vyzerá, že všetko funguje, ale súbor zmizne pri každom redeployi aj s celým
denníkom. `lumen:doctor` to preto v produkcii hlási ako chybu. Vždy nastav:

```env
DB_CONNECTION=pgsql
DB_HOST=<nazov-postgres-sluzby-v-coolify>
```
