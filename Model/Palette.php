<?php

namespace Kanboard\Plugin\Pulse\Model;

/**
 * Stable colours: per-series (user or project) slots and per-activity-type colours.
 */
class Palette
{
    public const SERIES = [
        'var(--chart-1, #2a78d6)',
        'var(--chart-2, #eb6834)',
        'var(--chart-3, #1baf7a)',
        'var(--chart-4, #eda100)',
        'var(--chart-5, #e87ba4)',
        'var(--chart-6, #008300)',
        'var(--chart-7, #6250d6)',
        'var(--chart-8, #0095b3)',
    ];
    public const OTHER = 'var(--muted-foreground, #898781)';
    public const TYPES = [
        'move' => self::SERIES[0],
        'task' => self::SERIES[5],
        'comment' => self::SERIES[1],
        'subtask' => self::SERIES[2],
        'file' => self::SERIES[3],
        'time' => self::SERIES[6],
    ];
    public const UNKNOWN_TYPE = self::SERIES[4];

    public static function typeColour(string $type): string
    {
        return self::TYPES[$type] ?? self::UNKNOWN_TYPE;
    }

    /**
     * The 8 heaviest ids get a series colour (preferred slot `id % 8`, linear probe to the
     * next free slot); the rest get OTHER. Ties go to the lower id.
     *
     * @param array<int, int|float> $weights id => weight
     * @return array<int, string> id => colour
     */
    public static function assign(array $weights): array
    {
        $ids = array_keys($weights);
        usort($ids, fn ($a, $b) => [$weights[$b], $a] <=> [$weights[$a], $b]);

        $slots = count(self::SERIES);
        $taken = [];
        $colours = [];
        foreach ($ids as $rank => $id) {
            if ($rank >= $slots) {
                $colours[$id] = self::OTHER;
                continue;
            }
            $slot = $id % $slots;
            while (isset($taken[$slot])) {
                $slot = ($slot + 1) % $slots;
            }
            $taken[$slot] = true;
            $colours[$id] = self::SERIES[$slot];
        }

        return $colours;
    }
}
