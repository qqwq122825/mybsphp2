<?php

namespace App\Files;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Throwable;
use ZipArchive;

final class TipaPackage
{
    private const MANIFEST = '~^Payload/[^/\\\\\x00]+\.app/Info\.plist\z~';

    // Validate the package layout only. Never extract or execute uploaded files.
    public static function valid(string $path): bool
    {
        if (! class_exists(ZipArchive::class)) {
            return self::validStandardZip($path);
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if (preg_match(self::MANIFEST, $zip->getNameIndex($i))) {
                    return true;
                }
            }

            return false;
        } finally {
            $zip->close();
        }
    }

    /** @return array{version:?string,build:?string}|null */
    public static function storedRelease(string $relativePath): ?array
    {
        // Each new upload gets its own immutable path. Also handle existing files.
        try {
            $path = Storage::disk('local')->path($relativePath);
            if (! is_file($path)) {
                return null;
            }
            $key = 'tipa:release:v1:'.hash('sha256', $path.':'.filesize($path).':'.filemtime($path));

            return Cache::remember($key, 3600, fn () => self::release($path) ?? []) ?: null;
        } catch (Throwable $e) {
            // Optional metadata must not prevent issuing or managing a link.
            report($e);

            return null;
        }
    }

    /** @return array{version:?string,build:?string}|null */
    public static function release(string $path): ?array
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $plist = self::standardZip($path, true);

        return is_string($plist) ? TipaPlist::read($plist) : null;
    }

    // Hosts without ext-zip: scan only the bounded ZIP directory and check
    // the manifest's matching local header. Reject multi-volume and ZIP64.
    public static function validStandardZip(string $path): bool
    {
        return self::standardZip($path, false) === true;
    }

    private static function standardZip(string $path, bool $read): bool|string
    {
        $size = filesize($path);
        if ($size < 22 || $size > 100 * 1024 * 1024) {
            return false;
        }
        $fp = fopen($path, 'rb');
        if (! $fp) {
            return false;
        }

        try {
            $tailSize = min($size, 65535 + 22);
            fseek($fp, -$tailSize, SEEK_END);
            $tail = fread($fp, $tailSize);
            $end = strrpos($tail, "PK\x05\x06");
            if ($end === false || $end + 22 > strlen($tail)) {
                return false;
            }
            $dir = unpack('vdisk/vstart/vhere/vcount/Vbytes/Voffset/vcomment', $tail, $end + 4);
            $limit = $size - $tailSize + $end;
            if ($dir['disk'] || $dir['start'] || $dir['here'] !== $dir['count'] || $dir['count'] === 65535
                || $end + 22 + $dir['comment'] !== $tailSize || $limit !== $dir['offset'] + $dir['bytes']) {
                return false;
            }

            $found = false;
            $manifest = false;
            $pos = $dir['offset'];
            for ($i = 0; $i < $dir['count']; $i++) {
                if ($pos + 46 > $limit || fseek($fp, $pos) !== 0) {
                    return false;
                }
                $header = fread($fp, 46);
                if (strlen($header) !== 46 || ! str_starts_with($header, "PK\x01\x02")) {
                    return false;
                }
                $entry = unpack('vflags/vmethod/x4/Vcrc/Vpacked/Vsize/vname/vextra/vcomment/vdisk/x6/Vlocal', $header, 8);
                $pos += 46 + $entry['name'] + $entry['extra'] + $entry['comment'];
                if ($pos > $limit || $entry['disk'] || ! $entry['name'] || $dir['offset'] < $entry['local'] + 30) {
                    return false;
                }
                $name = fread($fp, $entry['name']);
                if (! preg_match(self::MANIFEST, $name)) {
                    continue;
                }

                fseek($fp, $entry['local']);
                $local = fread($fp, 30);
                if (strlen($local) !== 30 || ! str_starts_with($local, "PK\x03\x04")) {
                    return false;
                }
                $lengths = unpack('vname/vextra', $local, 26);
                if ($lengths['name'] !== $entry['name'] || fread($fp, $lengths['name']) !== $name
                    || $dir['offset'] < $entry['local'] + 30 + $lengths['name'] + $lengths['extra'] + $entry['packed']) {
                    return false;
                }
                if ($read) {
                    // No extraction to disk. Bound both the input and inflated output.
                    if ($found || ($entry['flags'] & 1) || $entry['size'] < 1 || $entry['size'] > 1048576
                        || $entry['packed'] < 1 || $entry['packed'] > 1100000
                        || ! in_array($entry['method'], [0, 8], true)
                        || fseek($fp, $lengths['extra'], SEEK_CUR) !== 0) {
                        return false;
                    }
                    $data = fread($fp, $entry['packed']);
                    if (strlen($data) !== $entry['packed']) {
                        return false;
                    }
                    $manifest = $entry['method'] === 8 ? @gzinflate($data, $entry['size']) : $data;
                    if ($manifest === false || strlen($manifest) !== $entry['size'] || crc32($manifest) !== $entry['crc']) {
                        return false;
                    }
                }
                $found = true;
            }

            return $found && $pos === $limit ? ($read ? $manifest : true) : false;
        } finally {
            fclose($fp);
        }
    }
}
