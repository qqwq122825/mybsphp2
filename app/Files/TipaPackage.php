<?php

namespace App\Files;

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

    // Hosts without ext-zip: scan only the bounded ZIP directory and check
    // the manifest's matching local header. Reject multi-volume and ZIP64.
    public static function validStandardZip(string $path): bool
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
            $pos = $dir['offset'];
            for ($i = 0; $i < $dir['count']; $i++) {
                if ($pos + 46 > $limit || fseek($fp, $pos) !== 0) {
                    return false;
                }
                $header = fread($fp, 46);
                if (strlen($header) !== 46 || ! str_starts_with($header, "PK\x01\x02")) {
                    return false;
                }
                $entry = unpack('Vpacked/x4/vname/vextra/vcomment/vdisk/x6/Vlocal', $header, 20);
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
                $found = true;
            }

            return $found && $pos === $limit;
        } finally {
            fclose($fp);
        }
    }
}
