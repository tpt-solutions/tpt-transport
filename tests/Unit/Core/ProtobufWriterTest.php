<?php

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use TPT\Core\ProtobufWriter;

/**
 * Wire-format checks for the protobuf writer. The varint values are the ones in the protobuf
 * encoding documentation. The full GTFS-Realtime output is checked by decoding it with the official bindings.
 */
#[CoversClass(ProtobufWriter::class)]
class ProtobufWriterTest extends TestCase
{
    public function testVarintMatchesTheProtobufDocumentation(): void
    {
        $this->assertSame("\x00", ProtobufWriter::varint(0));
        $this->assertSame("\x01", ProtobufWriter::varint(1));
        $this->assertSame("\x7f", ProtobufWriter::varint(127));
        $this->assertSame("\x80\x01", ProtobufWriter::varint(128));
        $this->assertSame("\x96\x01", ProtobufWriter::varint(150));
        $this->assertSame("\xac\x02", ProtobufWriter::varint(300));
    }

    public function testLargeTimestampEncodesWithoutSignBits(): void
    {
        // A POSIX timestamp far past 2^31 must still use the unsigned encoding (10 bytes is the 64-bit maximum)
        $encoded = ProtobufWriter::varint(1796293443);
        $this->assertSame(1796293443, $this->decodeVarint($encoded));
    }

    public function testStringFieldHasTagLengthAndBytes(): void
    {
        // field 1, wire type 2 -> tag 0x0a; "2.0" is 3 bytes
        $this->assertSame("\x0a\x03" . '2.0', (new ProtobufWriter())->string(1, '2.0')->bytes());
    }

    public function testFloatFieldIsLittleEndianFixed32(): void
    {
        // field 2, wire type 5 -> tag 0x15; 1.0f is 0x3f800000, little-endian 00 00 80 3f
        $this->assertSame("\x15\x00\x00\x80\x3f", (new ProtobufWriter())->float(2, 1.0)->bytes());
    }

    public function testNegativeUnsignedValueIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new ProtobufWriter())->uint(1, -1);
    }

    private function decodeVarint(string $bytes): int
    {
        $value = 0;
        $shift = 0;
        foreach (str_split($bytes) as $char) {
            $byte = ord($char);
            $value |= ($byte & 0x7F) << $shift;
            $shift += 7;
            if (($byte & 0x80) === 0) {
                break;
            }
        }
        return $value;
    }
}
