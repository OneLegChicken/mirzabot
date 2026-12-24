<?php

declare(strict_types=1);

function mirza_cron_is_due(string $expression, ?DateTimeInterface $now = null): bool
{
    $now = $now ?? new DateTimeImmutable('now');
    $parts = preg_split('/\s+/', trim($expression));
    if ($parts === false || count($parts) !== 5) {
        return false;
    }

    [$minute, $hour, $day, $month, $weekday] = $parts;
    $values = [
        (int) $now->format('i'),
        (int) $now->format('G'),
        (int) $now->format('j'),
        (int) $now->format('n'),
        (int) $now->format('w'),
    ];
    $fields = [$minute, $hour, $day, $month, $weekday];
    $mins = [0, 0, 1, 1, 0];

    for ($i = 0; $i < 5; $i++) {
        if (!mirza_cron_field_matches($fields[$i], $values[$i], $mins[$i])) {
            return false;
        }
    }

    return true;
}

function mirza_cron_field_matches(string $field, int $value, int $min): bool
{
    foreach (explode(',', $field) as $piece) {
        $piece = trim($piece);
        if ($piece === '') {
            continue;
        }

        $step = 1;
        if (strpos($piece, '/') !== false) {
            [$piece, $stepRaw] = explode('/', $piece, 2);
            $step = max(1, (int) $stepRaw);
        }

        if ($piece === '*' || $piece === '') {
            if ($step === 1 || ($value - $min) % $step === 0) {
                return true;
            }
            continue;
        }

        if (strpos($piece, '-') !== false) {
            [$start, $end] = array_map('intval', explode('-', $piece, 2));
            if ($value >= $start && $value <= $end && ($step === 1 || ($value - $start) % $step === 0)) {
                return true;
            }
            continue;
        }

        $exact = (int) $piece;
        if ($value === $exact && ($step === 1 || ($value - $min) % $step === 0)) {
            return true;
        }
    }

    return false;
}
