<?php

namespace Tests\Unit;

use App\Files\TipaPackage;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class TipaPackageTest extends TestCase
{
    public function test_portable_zip_reader_checks_both_headers_and_directory_boundaries(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'tipa-test');
        try {
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            $zip->addFromString('Payload/Test.app/notes.txt', 'text');
            $zip->addFromString('Payload/Test.app/Info.plist', '<plist/>');
            $zip->addFromString('another.txt', 'abc');
            $zip->setArchiveComment('demo');
            $zip->close();
            $bytes = file_get_contents($path);
            $this->assertTrue(TipaPackage::validStandardZip($path));
            foreach ([
                substr($bytes, 0, -1),
                str_replace('Info.plist', 'notes.html', $bytes),
                substr_replace($bytes, 'X', strpos($bytes, 'Info.plist'), 1),
                substr_replace($bytes, 'X', strrpos($bytes, "PK\x01\x02"), 1),
                substr_replace($bytes, "\xff\xff\xff\xff", strrpos($bytes, "PK\x05\x06") + 16, 4),
                "PK\x03\x04Payload/Demo.app/Info.plist",
            ] as $bad) {
                file_put_contents($path, $bad);
                clearstatcache(true, $path);
                $this->assertFalse(TipaPackage::validStandardZip($path));
            }
        } finally {
            unlink($path);
        }
    }
}
