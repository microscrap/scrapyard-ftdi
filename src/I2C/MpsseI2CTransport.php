<?php

namespace Microscrap\ScrapyardFTDI\I2C;

use GeneralPurposeIO\Contracts\I2C\WritesLeadFromMemory;
use GeneralPurposeIO\Contracts\NutsAndBolts\SegmentKind;
use GeneralPurposeIO\Contracts\NutsAndBolts\Transaction;
use GeneralPurposeIO\Contracts\NutsAndBolts\TransactionOutcome;
use GeneralPurposeIO\Contracts\NutsAndBolts\TransactionSegment;
use GeneralPurposeIO\Contracts\NutsAndBolts\Transacts;
use GeneralPurposeIO\Contracts\NutsAndBolts\WritesFromMemory;
use GeneralPurposeIO\I2C\I2CTransport;
use GeneralPurposeIO\NutsAndBolts\I2CMessage;
use GeneralPurposeIO\NutsAndBolts\I2CMessages;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseEngine;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseReply;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseStream;

/**
 * One slave on an MPSSE engine's I2C bus. Messages joined by repeated STARTs are sent one stream each, so the next one
 * starts only once the chip acknowledged every byte of the one before; a NACK ends the group with a STOP. Memory named
 * by address goes between libusb and that address; PHP never holds its bytes.
 */
class MpsseI2CTransport extends I2CTransport implements Transacts, WritesFromMemory, WritesLeadFromMemory
{
    public function __construct(
        int $address,
        protected readonly MpsseEngine $engine,
    ) {
        parent::__construct($address);
    }

    public function handle(): MpsseEngine
    {
        return $this->engine;
    }

    /** Whether a chip acknowledges the address, asked with an empty write. */
    public function probe(): bool
    {
        return $this->call([new I2CMessage(false, [])]) !== false;
    }

    public function read(int $len): array|false
    {
        $this->ensureFits($len);

        $in = $this->call([$this->reading($len)]);

        return $in === false ? false : bytes2array($in);
    }

    public function write(array|string $data): int
    {
        return $this->writeLeadFrom($data, []);
    }

    public function writeRead(array|string $bytes_to_write, int $bytes_to_read): array|false
    {
        $out = is_array($bytes_to_write) ? array2bytes($bytes_to_write) : $bytes_to_write;

        $this->ensureFits(strlen($out));
        $this->ensureFits($bytes_to_read);

        $in = $this->call([$this->writing($out), $this->reading($bytes_to_read)]);

        return $in === false ? false : bytes2array($in);
    }

    /** The bytes at each [address, length] span, in order, as one write message. */
    public function writeFrom(array $spans): int
    {
        return $this->writeLeadFrom('', $spans);
    }

    /** $lead, then the bytes at each [address, length] span, as one write message (one START). */
    public function writeLeadFrom(array|string $lead, array $spans): int
    {
        $message = $this->writing(is_array($lead) ? array2bytes($lead) : $lead, $spans);

        $this->ensureFits($message->length());

        return $this->call([$message]) === false ? -1 : $message->length();
    }

    /** Each chunk is its own message behind a repeated START, one STOP at the end: the same framing as Linux I2C_RDWR. */
    public function bulkWrite(array|string $messages): array|false
    {
        $chunks = static::normalizeBulkMessages($messages);

        foreach ($chunks as $chunk) {
            $this->ensureFits(strlen($chunk));
        }

        if ($chunks === []) {
            $this->ensureOpen();

            return [];
        }

        return $this->call(array_map(fn (string $chunk): I2CMessage => $this->writing($chunk), $chunks)) === false
            ? false
            : array_map('strlen', $chunks);
    }

    /** Each group of messages is a START, a repeated START between messages, and a STOP. */
    public function transact(Transaction $transaction): TransactionOutcome
    {
        $steps = I2CMessages::of($transaction, static::class);

        $this->ensureOpen();
        $this->awaitTurn();

        $reads = [];

        foreach ($steps as $position => $step) {
            if ($step instanceof TransactionSegment) {
                $step->kind === SegmentKind::LINE
                    ? $step->line->write($step->level)
                    : $this->engine->turn(fn () => $this->engine->pause($step->microseconds));

                continue;
            }

            if (! $this->group($step, $reads)) {
                return TransactionOutcome::refused($position, $reads);
            }
        }

        return TransactionOutcome::completed($reads);
    }

    /** The engine belongs to the bus; the driver's disconnect() closes it. */
    protected function release(): void {}

    /**
     * @param  non-empty-list<I2CMessage>  $messages
     * @return string|false what came in; false when the chip refused or the board did not answer
     */
    private function call(array $messages): string|false
    {
        $this->ensureOpen();
        $this->awaitTurn();

        $reads = [];

        return $this->group($messages, $reads) ? implode('', $reads) : false;
    }

    /** @param  list<array{int, int}>  $spans */
    private function writing(string $lead, array $spans = []): I2CMessage
    {
        $segments = $lead === '' ? [] : [new TransactionSegment(SegmentKind::WRITE, strlen($lead), $lead)];

        foreach ($spans as [$address, $length]) {
            $segments[] = new TransactionSegment(SegmentKind::WRITE_FROM, $length, from: $address);
        }

        return new I2CMessage(false, $segments);
    }

    private function reading(int $length): I2CMessage
    {
        return new I2CMessage(true, $length > 0 ? [new TransactionSegment(SegmentKind::READ, $length)] : []);
    }

    /**
     * @param  non-empty-list<I2CMessage>  $messages
     * @param  list<string>  $reads  gains one string per read that stays in PHP, once the whole group went well
     */
    private function group(array $messages, array &$reads): bool
    {
        return $this->engine->turn(function () use ($messages, &$reads): bool {
            $in = [];
            $last = array_key_last($messages);

            foreach ($messages as $i => $message) {
                $stream = new MpsseStream;
                $acknowledged = $this->record($stream, $message, $in);

                if ($i === $last) {
                    $this->engine->i2cStop($stream);
                }

                $carried = $this->engine->send($stream);

                if ($carried && array_all($acknowledged, fn (MpsseReply $bits): bool => $bits->acknowledged())) {
                    continue;
                }

                if ($i !== $last || ! $carried) {
                    $this->engine->i2cStop($stream = new MpsseStream);
                    $this->engine->send($stream);
                }

                return false;
            }

            array_push($reads, ...array_map(fn (MpsseReply $reply): string => $reply->bytes, $in));

            return true;
        });
    }

    /**
     * One message: a START, the address, the bytes.
     *
     * @param  list<MpsseReply>  $in  gains the replies that stay in PHP
     * @return non-empty-list<MpsseReply> the chip's acknowledge bits
     */
    private function record(MpsseStream $stream, I2CMessage $message, array &$in): array
    {
        $this->engine->i2cStart($stream);
        $bits = [$this->engine->i2cWrite($stream, chr($this->address << 1 | (int) $message->reads))];
        $last = array_key_last($message->segments);

        foreach ($message->segments as $position => $segment) {
            if ($message->reads) {
                $reply = $this->engine->i2cRead($stream, $segment->length, $segment->into, $position === $last);

                if ($segment->into === 0) {
                    $in[] = $reply;
                }

                continue;
            }

            $bits[] = $segment->kind === SegmentKind::WRITE_FROM
                ? $this->engine->i2cWriteFrom($stream, $segment->from, $segment->length)
                : $this->engine->i2cWrite($stream, $segment->bytes);
        }

        return $bits;
    }
}
