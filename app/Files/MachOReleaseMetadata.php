<?php

namespace App\Files;

final class MachOReleaseMetadata
{
    /** @return array{schema:int,component:string,version:string,build:string,protocol:int}|null */
    public function read(string $path): ?array
    {
        if (! is_file($path) || filesize($path) > 16 * 1024 * 1024) {
            return null;
        }
        $data = file_get_contents($path, false, null, 0, 16 * 1024 * 1024 + 1);
        if ($data === false || strlen($data) < 32 || strlen($data) > 16 * 1024 * 1024) {
            return null;
        }
        $slices = [[0, strlen($data)]];
        $magic = bin2hex(substr($data, 0, 4));
        if (in_array($magic, ['cafebabe', 'cafebabf'], true)) {
            $wide = $magic === 'cafebabf';
            $count = $this->u32($data, 4, true);
            $stride = $wide ? 32 : 20;
            if ($count < 1 || $count > 32 || 8 + $count * $stride > strlen($data)) {
                return null;
            }
            $slices = [];
            for ($i = 0; $i < $count; $i++) {
                $a = 8 + $i * $stride;
                $offset = $wide ? $this->u64($data, $a + 8, true) : $this->u32($data, $a + 8, true);
                $size = $wide ? $this->u64($data, $a + 16, true) : $this->u32($data, $a + 12, true);
                if ($offset < 8 + $count * $stride || $size < 32 || $offset > strlen($data) || $size > strlen($data) - $offset) {
                    return null;
                }
                $slices[] = [$offset, $size];
            }
        }
        $result = null;
        foreach ($slices as [$start, $size]) {
            $value = $this->slice($data, $start, $size);
            if ($value === null || ($result !== null && $result !== $value)) {
                return null;
            }
            $result = $value;
        }

        return $result;
    }

    /** @return array{schema:int,component:string,version:string,build:string,protocol:int}|null */
    private function slice(string $data, int $start, int $size): ?array
    {
        if ($size < 32 || $this->u32($data, $start) !== 0xFEEDFACF || $this->u32($data, $start + 12) !== 2) {
            return null;
        }
        $count = $this->u32($data, $start + 16);
        $bytes = $this->u32($data, $start + 20);
        if ($count > 1024 || $bytes > $size - 32) {
            return null;
        }
        $position = $start + 32;
        $end = $position + $bytes;
        $result = null;
        for ($i = 0; $i < $count; $i++) {
            if ($end - $position < 8) {
                return null;
            }
            $command = $this->u32($data, $position);
            $length = $this->u32($data, $position + 4);
            if ($length < 8 || $length > $end - $position) {
                return null;
            }
            if ($command === 0x19) {
                if ($length < 72) {
                    return null;
                }
                $sections = $this->u32($data, $position + 64);
                if ($sections > intdiv($length - 72, 80)) {
                    return null;
                }
                for ($j = 0; $j < $sections; $j++) {
                    $a = $position + 72 + 80 * $j;
                    if (rtrim(substr($data, $a, 16), "\0") === '__mtxver' && rtrim(substr($data, $a + 16, 16), "\0") === '__TEXT') {
                        $n = $this->u64($data, $a + 40);
                        $offset = $this->u32($data, $a + 48);
                        if ($result !== null || $n < 1 || $n > 4096 || $offset < 32 + $bytes || $offset > $size || $n > $size - $offset) {
                            return null;
                        }
                        $v = json_decode(substr($data, $start + $offset, $n), true);
                        if (! is_array($v) || ($v['schema'] ?? null) !== 1 || ($v['component'] ?? null) !== 'mdh' || ($v['protocol'] ?? null) !== 1) {
                            return null;
                        }
                        foreach (['version', 'build'] as $key) {
                            if (! is_string($v[$key] ?? null) || strlen($v[$key]) > 32 || ! preg_match('/\A[0-9]+(?:\.[0-9]+){0,2}\z/', $v[$key])) {
                                return null;
                            }
                        }
                        $result = ['schema' => 1, 'component' => 'mdh', 'version' => $v['version'], 'build' => $v['build'], 'protocol' => 1];
                    }
                }
            }
            $position += $length;
        }

        return $position === $end ? $result : null;
    }

    private function u32(string $data, int $offset, bool $big = false): int
    {
        return unpack($big ? 'Nvalue' : 'Vvalue', substr($data, $offset, 4))['value'];
    }

    private function u64(string $data, int $offset, bool $big = false): int
    {
        $low = $this->u32($data, $offset + ($big ? 4 : 0), $big);
        $high = $this->u32($data, $offset + ($big ? 0 : 4), $big);

        // Every input is bounded to16MiB; an overflowing value is never a valid range.
        return $high === 0 ? $low : PHP_INT_MAX;
    }
}
