<?php

namespace Microscrap\ScrapyardFTDI\SPI;

use Closure;
use GeneralPurposeIO\Contracts\NutsAndBolts\SegmentKind;
use GeneralPurposeIO\Contracts\NutsAndBolts\Transaction;
use GeneralPurposeIO\Contracts\NutsAndBolts\TransactionOutcome;
use GeneralPurposeIO\Contracts\NutsAndBolts\TransactionSegment;
use GeneralPurposeIO\Contracts\NutsAndBolts\Transacts;
use GeneralPurposeIO\Contracts\NutsAndBolts\WritesFromMemory;
use GeneralPurposeIO\SPI\SPITransport;
use Microscrap\ScrapyardFTDI\Digital\MpsseDigitalOutputTransport;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseEngine;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseReply;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseStream;

/**
 * One chip select on a shared MPSSE engine. A call is one stream: clock, chip select down, the data, chip select up.
 * So is a whole transaction, with the pins of the same board moved inside it; only a pause, or a pin some other driver
 * holds, ends a stream, and the engine has run all of it by then. Inside select() chip select goes down with the first
 * call and up at the end. Memory named by address goes between libusb and that address; PHP never holds its bytes.
 */
class MpsseSPITransport extends SPITransport implements Transacts, WritesFromMemory
{
    /** Chip select is low, as far as the recorded commands go. */
    private bool $down = false;

    public function __construct(
        int $chip_select,
        protected readonly MpsseEngine $engine,
    ) {
        parent::__construct($chip_select);
    }

    public function handle(): MpsseEngine
    {
        return $this->engine;
    }

    public function speed(int $hz): static
    {
        $this->ensureOpen();
        $this->hz = $hz;

        return $this;
    }

    public function read(int $len): array|false
    {
        $in = $this->call(fn (MpsseStream $stream): array => $len > 0 ? [$this->engine->spiRead($stream, $len)] : []);

        return $in === false ? false : bytes2array($in);
    }

    public function write(array|string $data): int
    {
        $data = is_array($data) ? array2bytes($data) : $data;
        $in = $this->call(fn (MpsseStream $stream): array => $this->put($stream, $data));

        return $in === false ? -1 : strlen($data);
    }

    public function transfer(array|string $data): array|false
    {
        $data = is_array($data) ? array2bytes($data) : $data;
        $in = $this->call(fn (MpsseStream $stream): array => $data === '' ? [] : [$this->engine->spiExchange($stream, $data)]);

        return $in === false ? false : bytes2array($in);
    }

    public function writeRead(array|string $bytes_to_write, int $bytes_to_read): array|false
    {
        $out = is_array($bytes_to_write) ? array2bytes($bytes_to_write) : $bytes_to_write;
        $in = $this->call(fn (MpsseStream $stream): array => [
            ...$this->put($stream, $out),
            ...($bytes_to_read > 0 ? [$this->engine->spiRead($stream, $bytes_to_read)] : []),
        ]);

        return $in === false ? false : bytes2array($in);
    }

    /** $spans ([address, length]) straight out of memory, in order, as one selection. */
    public function writeFrom(array $spans): int
    {
        $in = $this->call(function (MpsseStream $stream) use ($spans): array {
            foreach ($spans as [$address, $length]) {
                $this->engine->spiWriteFrom($stream, $address, $length);
            }

            return [];
        });

        return $in === false ? -1 : array_sum(array_column($spans, 1));
    }

    public function transact(Transaction $transaction): TransactionOutcome
    {
        $segments = $transaction->segments();
        $leaves = array_any($segments, fn (TransactionSegment $segment): bool => $segment->kind === SegmentKind::LINE && ! $this->shares($segment));

        $this->ensureOpen();

        // another driver's line may hand the stack to another fiber: select() keeps the bus this slave's meanwhile
        return $leaves && ! $this->selected()
            ? $this->select(fn (): TransactionOutcome => $this->run($segments, false))
            : $this->run($segments, $this->selected());
    }

    /** Chip select goes down with the first bytes; nothing to send yet. */
    protected function beginSelection(): void {}

    protected function endSelection(): void
    {
        $this->letGo();
    }

    /** One turn on the engine from chip select down to chip select up. */
    protected function whileSelected(Closure $selection): mixed
    {
        return $this->engine->turn($selection);
    }

    /** The engine belongs to the bus; the driver's disconnect() closes it. */
    protected function release(): void {}

    /** @return list<MpsseReply> none: a write brings nothing in */
    private function put(MpsseStream $stream, string $bytes): array
    {
        if ($bytes !== '') {
            $this->engine->spiWrite($stream, $bytes);
        }

        return [];
    }

    /**
     * One call as one stream.
     *
     * @param  Closure(MpsseStream): list<MpsseReply>  $io
     * @return string|false what came in; false when the stream was lost
     */
    private function call(Closure $io): string|false
    {
        $this->ensureOpen();

        $held = $this->selected();

        return $this->engine->turn(function () use ($io, $held): string|false {
            $stream = new MpsseStream;
            $this->takeDown($stream);
            $replies = $io($stream);

            if (! $held) {
                $this->bringUp($stream);
            }

            return $this->engine->send($stream)
                ? implode('', array_map(fn (MpsseReply $reply): string => $reply->bytes, $replies))
                : false;
        });
    }

    /** @param  list<TransactionSegment>  $segments */
    private function run(array $segments, bool $held): TransactionOutcome
    {
        return $this->engine->turn(function () use ($segments, $held): TransactionOutcome {
            $stream = new MpsseStream;
            $since = 0;             // the first segment of $stream
            $replies = [];          // what read() and exchange() brought so far, and what $stream will bring
            $arrived = 0;           // how many of them are in

            $send = function (int $next) use (&$stream, &$since, &$replies, &$arrived): bool {
                if (! $this->engine->send($stream)) {
                    return false;
                }

                [$stream, $since, $arrived] = [new MpsseStream, $next, count($replies)];

                return true;
            };
            $reads = function () use (&$replies, &$arrived): array {
                return array_map(fn (MpsseReply $reply): string => $reply->bytes, array_slice($replies, 0, $arrived));
            };

            try {
                foreach ($segments as $position => $segment) {
                    if ($segment->kind === SegmentKind::WAIT || ($segment->kind === SegmentKind::LINE && ! $this->shares($segment))) {
                        if (! $send($position)) {
                            return TransactionOutcome::refused($since, $reads());
                        }

                        $segment->kind === SegmentKind::WAIT
                            ? $this->engine->pause($segment->microseconds)
                            : $segment->line->write($segment->level);
                        $since = $position + 1;

                        continue;
                    }

                    if (! is_null($reply = $this->record($stream, $segment, $held))) {
                        $replies[] = $reply;
                    }
                }

                if (! $held) {
                    $this->bringUp($stream);
                }

                return $send(count($segments))
                    ? TransactionOutcome::completed($reads())
                    : TransactionOutcome::refused($since, $reads());
            } finally {
                if (! $held) {
                    $this->letGo();         // a stream was lost, or a line threw, with chip select down
                }
            }
        });
    }

    /** Adds one segment to $stream; answers the reply that stays in PHP, if it brings one. */
    private function record(MpsseStream $stream, TransactionSegment $segment, bool $held): ?MpsseReply
    {
        if ($segment->kind === SegmentKind::LINE) {
            $this->engine->level($stream, $segment->line->pin, $segment->level);

            return null;
        }

        if ($segment->kind === SegmentKind::RELEASE) {
            if (! $held) {
                $this->bringUp($stream);
            }

            return null;
        }

        $this->takeDown($stream);

        switch ($segment->kind) {
            case SegmentKind::WRITE:
                $this->engine->spiWrite($stream, $segment->bytes);

                return null;
            case SegmentKind::WRITE_FROM:
                $this->engine->spiWriteFrom($stream, $segment->from, $segment->length);

                return null;
            case SegmentKind::READ_INTO:
                $this->engine->spiRead($stream, $segment->length, $segment->into);

                return null;
            case SegmentKind::EXCHANGE_INTO:
                $this->engine->spiExchangeInto($stream, $segment->from, $segment->into, $segment->length);

                return null;
            case SegmentKind::READ:
                return $this->engine->spiRead($stream, $segment->length);
            default:
                return $this->engine->spiExchange($stream, $segment->bytes);
        }
    }

    /** Whether a line segment's pin is on this very engine. */
    private function shares(TransactionSegment $segment): bool
    {
        return $segment->line instanceof MpsseDigitalOutputTransport && $segment->line->sharesEngine($this->engine);
    }

    private function takeDown(MpsseStream $stream): void
    {
        if ($this->down) {
            return;
        }

        $this->engine->clock($stream, $this->hz ?? $this->engine->hz);
        $this->engine->select($stream, $this->chip_select);
        $this->down = true;
    }

    private function bringUp(MpsseStream $stream): void
    {
        if ($this->down) {
            $this->engine->deselect($stream, $this->chip_select);
            $this->down = false;
        }
    }

    private function letGo(): void
    {
        if ($this->down) {
            $this->bringUp($stream = new MpsseStream);
            $this->engine->send($stream);
        }
    }
}
