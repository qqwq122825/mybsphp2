<?php

namespace App\Applications;

use App\Models\Application;

final class HeartbeatRuntimePayload
{
    /** @return list<string> complete verification string, two reserved slots, protocol marker */
    public function fields(Application $application, string $rawHint): array
    {
        $empty = ['', '', '', ''];
        $hint = strlen($rawHint) <= 512 ? json_decode($rawHint, true) : null;
        if (! is_array($hint) || ! empty($hint['tm']) || ! empty($hint['dc']) || ! empty($hint['c'])) {
            return $empty;
        }
        // A clean heartbeat automatically receives runtime values. Neither
        // runtime_request nor role is a security boundary or a release gate.
        $crcFlags = array_intersect_key($hint, ['cf' => true, 'cm' => true]);
        if ($crcFlags === [] || array_filter($crcFlags, static fn (mixed $value): bool => ! in_array($value, [0, false], true))) {
            return $empty;
        }
        $payload = $application->verificationData();
        if ($payload === '') {
            return $empty;
        }

        // Opaque application text: no trimming, splitting, numeric conversion or
        // secondary encoding. The gateway still authenticates/encrypts the reply.
        // A distinct marker prevents old numeric decoders from treating it as a1.
        return [$payload, '', '', 'runtime-string-v1'];
    }
}
