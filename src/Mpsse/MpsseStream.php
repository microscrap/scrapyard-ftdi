<?php

namespace Microscrap\ScrapyardFTDI\Mpsse;

/**
 * One run of MPSSE commands: command bytes, spans of memory sent from their address between them, and the replies they
 * bring. The engine reads one stream of bytes and does not see where one USB transfer ends and the next begins.
 */
final class MpsseStream
{
    /** @var list<string|array{int, int}> command bytes, or a span as [address, length]; none longer than one transfer */
    public private(set) array $out = [];

    /** @var list<MpsseReply> in the order the engine answers */
    public private(set) array $replies = [];

    public function append(string $bytes): static
    {
        $last = array_key_last($this->out);

        if (! is_null($last) && is_string($this->out[$last])) {
            $bytes = $this->out[$last].$bytes;
            array_pop($this->out);
        }

        array_push($this->out, ...str_split($bytes, MpsseLimit::TRANSFER->value));

        return $this;
    }

    public function appendFrom(int $address, int $length): static
    {
        $this->out[] = [$address, $length];

        return $this;
    }

    public function expect(int $length, int $into = 0): MpsseReply
    {
        return $this->replies[] = new MpsseReply($length, $into);
    }

    public function isEmpty(): bool
    {
        return $this->out === [];
    }

    /** Bytes both ways: what the engine has to clock or run. */
    public function length(): int
    {
        return $this->replyLength() + array_sum(array_map(fn (string|array $part): int => self::lengthOf($part), $this->out));
    }

    public function replyLength(): int
    {
        return array_sum(array_map(fn (MpsseReply $reply): int => $reply->length, $this->replies));
    }

    /**
     * The replies as reads: neighbours kept in PHP share one, a reply for an address is one of its own.
     *
     * @return list<non-empty-list<MpsseReply>>
     */
    public function reads(): array
    {
        $reads = [];
        $joins = false;

        foreach ($this->replies as $reply) {
            if ($joins && $reply->into === 0) {
                $reads[array_key_last($reads)][] = $reply;
            } else {
                $reads[] = [$reply];
            }

            $joins = $reply->into === 0;
        }

        return $reads;
    }

    /** @param  string|array{int, int}  $part */
    public static function lengthOf(string|array $part): int
    {
        return is_string($part) ? strlen($part) : $part[1];
    }
}
