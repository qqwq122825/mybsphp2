<?php

namespace Tests\Feature;

use App\Applications\HeartbeatRuntimePayload;
use App\Models\Application;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RuntimeCrcHintCompatibilityTest extends TestCase
{
    public static function flags(): array
    {
        return [
            'new cf clean' => [['cf' => 0], true],
            'legacy cm clean' => [['cm' => 0], true],
            'new false' => [['cf' => false], true],
            'legacy false' => [['cm' => false], true],
            'both clean' => [['cf' => 0, 'cm' => 0], true],
            'all status flags clean' => [['cf' => 0, 'tm' => 0, 'dc' => 0, 'c' => 0], true],
            'legacy role ignored' => [['cf' => 0, 'role' => 'launcher'], true],
            'new mismatch' => [['cf' => 1], false],
            'old mismatch' => [['cm' => 1], false],
            'new positive not hidden by old' => [['cf' => 1, 'cm' => 0], false],
            'old positive not hidden by new' => [['cf' => 0, 'cm' => 1], false],
            'new string positive' => [['cf' => '1', 'cm' => 0], false],
            'old string positive' => [['cf' => 0, 'cm' => '1'], false],
            'new bool positive' => [['cf' => true, 'cm' => 0], false],
            'old bool positive' => [['cf' => 0, 'cm' => true], false],
            'both missing' => [[], false],
            'new unknown' => [['cf' => null], false],
            'old unknown' => [['cm' => null], false],
            'new unknown plus old clean' => [['cf' => null, 'cm' => 0], false],
            'old unknown plus new clean' => [['cf' => 0, 'cm' => null], false],
            'new malformed' => [['cf' => []], false],
            'old malformed' => [['cm' => []], false],
            'new zero string not explicit clean' => [['cf' => '0'], false],
            'old zero string remains invalid' => [['cm' => '0'], false],
            'new arbitrary number' => [['cf' => 2], false],
            'old arbitrary number' => [['cm' => 2], false],
            'structural verdict' => [['cf' => 0, 'tm' => 1], false],
            'decoy verdict' => [['cf' => 0, 'dc' => 1], false],
            'confirmation verdict' => [['cf' => 0, 'c' => 1], false],
        ];
    }

    #[DataProvider('flags')]
    public function test_runtime_flags_require_explicit_clean_value_and_never_override_anomaly(array $hint, bool $released): void
    {
        $software = new Application(['payload_mode' => 'constant', 'payload_value_ciphertext' => '0x1,0x2,0x3']);
        $fields = app(HeartbeatRuntimePayload::class)->fields($software, json_encode($hint, JSON_THROW_ON_ERROR), '1');
        $this->assertSame($released, $fields[3] === 'runtime-v1');
        if (! $released) {
            $this->assertSame(['', '', '', ''], $fields);
        }
    }

    public function test_cf_does_not_override_periodic_requests_or_invalid_json(): void
    {
        $software = new Application(['payload_mode' => 'constant', 'payload_value_ciphertext' => '0x1,0x2,0x3']);
        $service = app(HeartbeatRuntimePayload::class);
        foreach (['0', '', 'true'] as $requested) {
            $this->assertSame(['', '', '', ''], $service->fields($software, '{"cf":0}', $requested));
        }
        foreach (['', 'not-json', '[]', '{"cf":0', str_repeat(' ', 513).'{"cf":0}'] as $hint) {
            $this->assertSame(['', '', '', ''], $service->fields($software, $hint, '1'));
        }
    }
}
