<?php

namespace App\Files;

use DOMDocument;
use DOMElement;
use UnexpectedValueException;

/** Only inspect two scalar values of the root dictionary, never nested bundles. */
final class TipaPlist
{
    private const KEYS = ['CFBundleShortVersionString' => 'version', 'CFBundleVersion' => 'build'];

    private int $table;

    private int $count;

    private int $offsetSize;

    private int $refSize;

    private function __construct(private readonly string $data) {}

    /** @return array{version:?string,build:?string}|null */
    public static function read(string $data): ?array
    {
        if ($data === '' || strlen($data) > 1048576) {
            return null;
        }
        try {
            $reader = new self($data);
            $values = str_starts_with($data, 'bplist00') ? $reader->binary() : $reader->xml();
        } catch (UnexpectedValueException) {
            return null;
        }
        $result = [];
        foreach (self::KEYS as $key => $field) {
            $value = trim($values[$key] ?? '');
            $result[$field] = preg_match('/\A[0-9A-Za-z][0-9A-Za-z.+_-]{0,63}\z/', $value) ? $value : null;
        }

        return $result['version'] === null && $result['build'] === null ? null : $result;
    }

    private function xml(): array
    {
        if (! class_exists(DOMDocument::class) || stripos($this->data, '<!ENTITY') !== false) {
            return [];
        }
        $doc = new DOMDocument;
        if (! @$doc->loadXML($this->data, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            || $doc->documentElement?->tagName !== 'plist') {
            return [];
        }
        $dict = $doc->documentElement->firstElementChild;
        if (! $dict instanceof DOMElement || $dict->tagName !== 'dict') {
            return [];
        }
        $values = [];
        for ($node = $dict->firstElementChild; $node; $node = $node->nextElementSibling) {
            if ($node->tagName !== 'key' || ! isset(self::KEYS[$node->textContent])) {
                continue;
            }
            $value = $node->nextElementSibling;
            if ($value && in_array($value->tagName, ['string', 'integer'], true) && ! $value->firstElementChild) {
                $values[$node->textContent] = $value->textContent;
            }
        }

        return $values;
    }

    private function binary(): array
    {
        $end = strlen($this->data) - 32;
        if ($end < 10) {
            return [];
        }
        $this->offsetSize = ord($this->data[$end + 6]);
        $this->refSize = ord($this->data[$end + 7]);
        $this->count = $this->number($end + 8, 8);
        $root = $this->number($end + 16, 8);
        $this->table = $this->number($end + 24, 8);
        if ($this->offsetSize < 1 || $this->offsetSize > 8 || $this->refSize < 1 || $this->refSize > 8
            || $this->count > 131072 || $this->table < 9 || $this->table > $end
            || $this->count * $this->offsetSize !== $end - $this->table) {
            return [];
        }
        $pos = $this->offset($root);
        $tag = ord($this->data[$pos++]);
        if (($tag >> 4) !== 13) {
            return [];
        }
        $items = $this->length($pos, $tag);
        if ($items > 4096 || $pos + 2 * $items * $this->refSize > $this->table) {
            return [];
        }
        $values = [];
        for ($i = 0; $i < $items; $i++) {
            $key = $this->scalar($pos + $i * $this->refSize);
            if ($key !== null && isset(self::KEYS[$key])) {
                $values[$key] = $this->scalar($pos + ($items + $i) * $this->refSize);
            }
        }

        return $values;
    }

    private function scalar(int $ref): ?string
    {
        $pos = $this->offset($this->number($ref, $this->refSize));
        $tag = ord($this->data[$pos++]);
        $type = $tag >> 4;
        if ($type === 1) {
            $width = 1 << ($tag & 15);

            return $pos + $width <= $this->table && $width <= 8 ? (string) $this->number($pos, $width) : null;
        }
        if (! in_array($type, [5, 6, 7], true)) {
            return null;
        }
        $length = $this->length($pos, $tag);
        if ($length > 128) {
            return null;
        }
        $bytes = $length * ($type === 6 ? 2 : 1);
        if ($pos + $bytes > $this->table) {
            throw new UnexpectedValueException;
        }
        $value = substr($this->data, $pos, $bytes);

        return $type === 6 ? mb_convert_encoding($value, 'UTF-8', 'UTF-16BE') : $value;
    }

    private function offset(int $index): int
    {
        if ($index >= $this->count) {
            throw new UnexpectedValueException;
        }
        $pos = $this->number($this->table + $index * $this->offsetSize, $this->offsetSize);
        if ($pos < 8 || $pos >= $this->table) {
            throw new UnexpectedValueException;
        }

        return $pos;
    }

    private function length(int &$pos, int $tag): int
    {
        if (($tag & 15) !== 15) {
            return $tag & 15;
        }
        if ($pos >= $this->table || ($marker = ord($this->data[$pos++])) < 0x10 || $marker > 0x13) {
            throw new UnexpectedValueException;
        }
        $width = 1 << ($marker & 15);
        $pos += $width;
        if ($pos > $this->table) {
            throw new UnexpectedValueException;
        }

        return $this->number($pos - $width, $width);
    }

    private function number(int $pos, int $bytes): int
    {
        $value = 0;
        for ($i = 0; $i < $bytes; $i++) {
            $value = ($value << 8) | ord($this->data[$pos + $i]);
        }
        if ($value < 0) {
            throw new UnexpectedValueException;
        }

        return $value;
    }
}
