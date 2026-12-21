<?php

namespace App\Applications;

use App\Models\Application;

final class HeartbeatRuntimePayload
{
    /** @return list<string> a1, a2, a3, protocol marker; never partial on invalid config */
    public function fields(Application $application, string $rawHint, string $requested): array
    {
        $empty = ['', '', '', ''];
        $hint = strlen($rawHint) <= 512 ? json_decode($rawHint, true) : null;
        if ($requested !== '1' || ! is_array($hint)
            || ! empty($hint['tm']) || ! empty($hint['dc']) || ! empty($hint['c'])) {
            return $empty;
        }
        // New clients send cf; old clients send cm. Require an explicit clean
        // flag, and never let either field hide a mismatch or unknown value.
        $crcFlags = array_intersect_key($hint, ['cf' => true, 'cm' => true]);
        if ($crcFlags === [] || array_filter($crcFlags, static fn (mixed $value): bool => ! in_array($value, [0, false], true))) {
            return $empty;
        }
        $parts = array_map('trim', explode(',', trim($application->verificationData())));
        if (! in_array(count($parts), [1, 3], true)) {
            return $empty;
        }
        $encoded = [];
        foreach ($parts as $part) {
            if (! preg_match('/\A0x[0-9a-fA-F]{1,8}\z/', $part) || hexdec(substr($part, 2)) === 0) {
                return $empty;
            }
            $encoded[] = app(DailyVerificationCodec::class)->encodePayload($part);
        }

        return [...array_pad($encoded, 3, ''), 'runtime-v1'];
    }
}
