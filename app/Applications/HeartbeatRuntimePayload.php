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
        if ($requested !== '1' || ! is_array($hint) || ($hint['role'] ?? null) !== 'helper'
            || ! array_key_exists('cm', $hint) || ! in_array($hint['cm'], [0, false], true)
            || ! empty($hint['tm']) || ! empty($hint['dc']) || ! empty($hint['c'])) {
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
