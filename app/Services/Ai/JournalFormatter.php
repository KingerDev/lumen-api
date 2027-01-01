<?php

namespace App\Services\Ai;

use App\Models\Entry;
use App\Models\HealthDay;

/** How journal entries and Health days read in a prompt. */
class JournalFormatter
{
    public function entry(Entry $entry): string
    {
        $local = $entry->localDate();
        $lines = ['### '.$local->format('Y-m-d H:i').($entry->template_name ? " ({$entry->template_name})" : '')];

        if ($entry->place_name || $entry->locality_name) {
            $lines[] = 'Miesto: '.($entry->locality_name ?: $entry->place_name);
        }

        $sections = collect($entry->sections ?? [])->filter(fn ($s) => trim($s['value'] ?? '') !== '');

        if ($sections->isNotEmpty()) {
            foreach ($sections as $s) {
                $lines[] = "- {$s['label']}: ".trim($s['value']);
            }
        } elseif (trim($entry->text) !== '') {
            // Templated entries mirror their sections into text; free-form ones
            // have only text.
            $lines[] = trim($entry->text);
        }

        return implode("\n", $lines);
    }

    public function health(HealthDay $health): string
    {
        $d = $health->data;
        $duration = $this->duration(...);
        $bits = [];

        if ($sleep = $d['sleep'] ?? null) {
            $detail = array_filter([
                isset($sleep['bedtime'], $sleep['wake']) ? "{$sleep['bedtime']}–{$sleep['wake']}" : null,
                isset($sleep['deepMin']) ? 'hlboký '.$duration($sleep['deepMin']) : null,
                isset($sleep['remMin']) ? 'REM '.$duration($sleep['remMin']) : null,
                isset($sleep['awakeMin']) ? 'hore '.$sleep['awakeMin'].' min' : null,
            ]);
            $total = $sleep['asleepMin'] ?? $sleep['inBedMin'] ?? null;
            if ($total !== null) {
                $bits[] = 'spánok '.$duration($total).($detail ? ' ('.implode(', ', $detail).')' : '');
            }
        }

        if (isset($d['steps'])) {
            $bits[] = number_format($d['steps'], 0, ',', ' ').' krokov';
        }
        if (isset($d['activeKcal'])) {
            $bits[] = "aktívne {$d['activeKcal']} kcal";
        }
        if (isset($d['restingHr'])) {
            $bits[] = "pokojový tep {$d['restingHr']}";
        }
        if (isset($d['hrv'])) {
            $bits[] = "HRV {$d['hrv']} ms";
        }
        if (! empty($d['workouts'])) {
            $bits[] = 'tréningy: '.collect($d['workouts'])->map(fn ($w) => "{$w['type']} {$w['minutes']} min")->implode(', ');
        }

        $day = $health->day->toDateString().' ('.$health->day->locale('sk')->dayName.')';

        return "- {$day}: ".($bits ? implode(', ', $bits) : 'bez údajov');
    }

    /** The same day in a few words, to sit next to an entry when a whole year is read at once. */
    public function healthBrief(HealthDay $health): string
    {
        $d = $health->data;
        $sleep = $d['sleep']['asleepMin'] ?? $d['sleep']['inBedMin'] ?? null;

        return implode(', ', array_filter([
            $sleep !== null ? 'spánok '.$this->duration($sleep) : null,
            isset($d['steps']) ? number_format($d['steps'], 0, ',', ' ').' krokov' : null,
            ...array_map(fn ($w) => "{$w['type']} {$w['minutes']} min", $d['workouts'] ?? []),
        ]));
    }

    public function duration(int $minutes): string
    {
        return intdiv($minutes, 60).' h '.($minutes % 60).' min';
    }
}
