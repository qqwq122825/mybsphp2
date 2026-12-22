<?php

namespace Tests\Unit;

use App\Files\TipaPackage;
use App\Files\TipaPlist;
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

    public function test_binary_and_xml_versions_come_from_the_root_of_the_main_bundle(): void
    {
        // Python plistlib: nested bundle Build 99 must not replace the root Build.
        $binary = hex2bin('62706c6973743030d30102030405065f101a434642756e646c6553686f727456657273696f6e537472696e675f100f434642756e646c6556657273696f6e554368696c6455322e332e341011d10207523939080f2c3e444a4c4f0000000000000101000000000000000800000000000000000000000000000052');
        $xml = '<?xml version="1.0"?><plist version="1.0"><dict>'
            .'<key>Child</key><dict><key>CFBundleVersion</key><string>99</string></dict>'
            .'<key>CFBundleShortVersionString</key><string>2.3.4</string>'
            .'<key>CFBundleVersion</key><integer>17</integer></dict></plist>';
        foreach ([ZipArchive::CM_STORE => $xml, ZipArchive::CM_DEFLATE => $binary] as $method => $plist) {
            $path = tempnam(sys_get_temp_dir(), 'tipa-version');
            try {
                $zip = new ZipArchive;
                $zip->open($path, ZipArchive::OVERWRITE);
                $zip->addFromString('Payload/Main.app/PlugIns/Other.appex/Info.plist', '<plist/>');
                $zip->addFromString('Payload/Main.app/Info.plist', $plist);
                $zip->setCompressionName('Payload/Main.app/Info.plist', $method);
                $zip->close();
                $this->assertSame(['version' => '2.3.4', 'build' => '17'], TipaPackage::release($path));
                if ($method === ZipArchive::CM_STORE) {
                    $bytes = file_get_contents($path);
                    file_put_contents($path, str_replace('2.3.4', '4.3.2', $bytes));
                    $this->assertNull(TipaPackage::release($path), 'CRC mismatch');
                }
            } finally {
                unlink($path);
            }
        }
        $this->assertNull(TipaPlist::read(substr($binary, 0, -4)));
        $this->assertNull(TipaPlist::read('bplist00'.str_repeat("\xff", 64)));
        $this->assertNull(TipaPlist::read('bplist00'.str_repeat("\0", 64)));
    }

    public function test_invalid_oversize_or_missing_metadata_does_not_block_listing(): void
    {
        $this->assertSame(['version' => null, 'build' => '42'], TipaPlist::read(
            '<plist><dict><key>CFBundleVersion</key><string>42</string></dict></plist>'
        ));
        $this->assertNull(TipaPlist::read('<plist/>'));
        $this->assertNull(TipaPlist::read('<!DOCTYPE plist [<!ENTITY demo "hello">]><plist/>'));
        $this->assertNull(TipaPlist::read('<plist><dict><key>CFBundleVersion</key><string>invalid build!</string></dict></plist>'));
        $path = tempnam(sys_get_temp_dir(), 'tipa-large');
        try {
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            $zip->addFromString('Payload/Main.app/Info.plist', str_repeat('a', 1048577));
            $zip->close();
            $this->assertTrue(TipaPackage::validStandardZip($path));
            $this->assertNull(TipaPackage::release($path));
        } finally {
            unlink($path);
        }
        $this->assertNull(TipaPackage::release($path));
    }
}
