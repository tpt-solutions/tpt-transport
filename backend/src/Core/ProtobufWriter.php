<?php

namespace TPT\Core;

/**
 * Minimal protobuf wire-format writer (proto2 style). Enough for the GTFS-Realtime messages the platform
 * serves; not a general-purpose protobuf library.
 *
 * Wire types: 0 varint, 1 fixed64 (double), 2 length-delimited (string, bytes, message), 5 fixed32 (float).
 */
class ProtobufWriter
{
    private string $buffer = '';

    public function bytes(): string
    {
        return $this->buffer;
    }

    /** Field holding a varint (uint32, uint64, enum, bool). */
    public function uint(int $field, int $value): self
    {
        if ($value < 0) {
            throw new \InvalidArgumentException("Field {$field}: unsigned value expected, got {$value}");
        }
        $this->buffer .= self::key($field, 0) . self::varint($value);
        return $this;
    }

    /** Field holding a 32-bit float (little-endian IEEE 754). */
    public function float(int $field, float $value): self
    {
        $this->buffer .= self::key($field, 5) . pack('g', $value);
        return $this;
    }

    /** Field holding a 64-bit double (little-endian IEEE 754). */
    public function double(int $field, float $value): self
    {
        $this->buffer .= self::key($field, 1) . pack('e', $value);
        return $this;
    }

    /** Field holding a UTF-8 string. */
    public function string(int $field, string $value): self
    {
        $this->buffer .= self::key($field, 2) . self::varint(strlen($value)) . $value;
        return $this;
    }

    /** Field holding an embedded message, given as the bytes that writer produced. */
    public function message(int $field, string $encoded): self
    {
        $this->buffer .= self::key($field, 2) . self::varint(strlen($encoded)) . $encoded;
        return $this;
    }

    public static function varint(int $value): string
    {
        $out = '';
        // PHP ints are signed 64-bit; protobuf varints are unsigned, so shift in logical steps
        do {
            $byte = $value & 0x7F;
            $value = ($value >> 7) & 0x01FFFFFFFFFFFFFF;
            if ($value !== 0) {
                $byte |= 0x80;
            }
            $out .= chr($byte);
        } while ($value !== 0);
        return $out;
    }

    private static function key(int $field, int $wireType): string
    {
        return self::varint(($field << 3) | $wireType);
    }
}
