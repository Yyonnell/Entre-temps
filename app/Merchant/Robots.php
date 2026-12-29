<?php

namespace App\Merchant;

/** Lecture minimale de robots.txt : groupe « * » (ou le nôtre), règle la plus longue gagnante, « Allow » à égalité. */
final class Robots
{
    public static function allows(string $txt, string $path): bool
    {
        $agent = strtolower((string) strtok(PublicFetch::AGENT, '/'));
        $groups = [];
        $names = [];
        $open = false;
        foreach (array_slice(preg_split('/\R/', $txt) ?: [], 0, 5000) as $line) {
            if (! preg_match('/^\s*(user-agent|allow|disallow)\s*:\s*([^#]*)/i', $line, $m)) {
                continue;
            }
            $key = strtolower($m[1]);
            $value = trim($m[2]);
            if ($key === 'user-agent') {
                $names = $open ? [...$names, strtolower($value)] : [strtolower($value)];
                $open = true;

                continue;
            }
            $open = false;
            foreach ($names as $n) {
                $groups[$n][] = [$key === 'allow', $value];
            }
        }
        $best = [-1, true];
        foreach ($groups[$agent] ?? $groups['*'] ?? [] as [$allow, $rule]) {
            if ($rule === '') {
                continue;
            }
            $regex = '#\A'.str_replace(['\*', '\$'], ['.*', '\z'], preg_quote($rule, '#')).'#';
            $length = strlen($rule);
            if (preg_match($regex, $path) === 1 && ($length > $best[0] || ($length === $best[0] && $allow))) {
                $best = [$length, $allow];
            }
        }

        return $best[1];
    }
}
