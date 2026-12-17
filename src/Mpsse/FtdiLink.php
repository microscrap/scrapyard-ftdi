<?php

namespace Microscrap\ScrapyardFTDI\Mpsse;

use Ftdi\FTDIContext;

/**
 * libftdi's asynchronous transfers on one open interface. The first read is submitted before anything is written, so
 * replies always have somewhere to land and a long stream never stalls on a full chip. Writes queue several deep;
 * reads go one at a time, since libftdi receives them all through one buffer of the context. Completions are polled:
 * on Linux they arrive as write-readiness, which stream_select does not watch, and on macOS on libusb's own pipe.
 */
final class FtdiLink implements MpsseLink
{
    public function __construct(
        private readonly FTDIContext $context,
    ) {}

    /** Seconds for a stream of $bytes at $hz: one, plus twice the time its bits take. */
    public static function patience(int $bytes, int $hz): float
    {
        return 1.0 + 16 * $bytes / max($hz, 1_000);
    }

    public function submit(MpsseStream $stream, int $hz): MpsseExchange
    {
        $exchange = new MpsseExchange($stream, self::patience($stream->length(), $hz));
        $exchange->deadline = microtime(true) + $exchange->patience;

        $this->advance($exchange);

        return $exchange;
    }

    public function poll(MpsseExchange $exchange, int $wait_us = 0): void
    {
        ftdi_handle_events_timeout($this->context, $wait_us);

        $this->advance($exchange);
    }

    public function restart(): bool
    {
        return ftdi_set_bitmode($this->context, 0, BITMODE_RESET) === 0
            && ftdi_set_bitmode($this->context, 0, BITMODE_MPSSE) === 0
            && ftdi_tcio_flush($this->context) === 0;
    }

    public function error(): string
    {
        return ftdi_get_error_string($this->context);
    }

    public function close(): void
    {
        ftdi_set_bitmode($this->context, 0, BITMODE_RESET);
        ftdi_usb_close($this->context);
        ftdi_free($this->context);
    }

    /** Collects what finished and hands USB what comes next. */
    private function advance(MpsseExchange $exchange): void
    {
        if (! $this->receive($exchange) || ! $this->send($exchange)) {
            $this->lose($exchange);

            return;
        }

        if ($exchange->sending === [] && is_null($exchange->reading)) {
            $exchange->settle(true);
        } elseif (microtime(true) >= $exchange->deadline) {
            $this->lose($exchange);
        }
    }

    private function receive(MpsseExchange $exchange): bool
    {
        while (true) {
            if (! is_null($exchange->reading)) {
                if (ftdi_transfer_completed($exchange->reading) === 0) {
                    return true;
                }

                if (! $this->collect($exchange)) {
                    return false;
                }
            }

            if ($exchange->unread === []) {
                return true;
            }

            $exchange->awaited = array_shift($exchange->unread);
            $exchange->reading = ftdi_read_data_submit($this->context, $this->awaitedLength($exchange), $exchange->awaited[0]->into);

            if (is_null($exchange->reading)) {
                return false;
            }
        }
    }

    private function collect(MpsseExchange $exchange): bool
    {
        [$transfer, $exchange->reading] = [$exchange->reading, null];
        $length = $this->awaitedLength($exchange);

        if ($exchange->awaited[0]->into !== 0) {
            $whole = ftdi_transfer_data_done($transfer) === $length;
        } else {
            $bytes = ftdi_transfer_read_done($transfer);
            $whole = $bytes !== false && strlen($bytes) === $length;
            $at = 0;

            foreach ($whole ? $exchange->awaited : [] as $reply) {
                $reply->bytes = substr($bytes, $at, $reply->length);
                $at += $reply->length;
            }
        }

        $exchange->awaited = [];
        $this->moved($exchange);

        return $whole;
    }

    private function send(MpsseExchange $exchange): bool
    {
        while ($exchange->sending !== [] && ftdi_transfer_completed($exchange->sending[0][0]) !== 0) {
            [$transfer, $length] = array_shift($exchange->sending);

            if (ftdi_transfer_data_done($transfer) !== $length) {
                return false;
            }

            $this->moved($exchange);
        }

        $next = array_splice($exchange->unsent, 0, 16 - count($exchange->sending));       // sixteen deep keeps the chip fed

        foreach ($next as $part) {
            $length = MpsseStream::lengthOf($part);
            $transfer = ftdi_write_data_submit($this->context, is_string($part) ? $part : $part[0], $length);

            if (is_null($transfer)) {
                return false;
            }

            $exchange->sending[] = [$transfer, $length];
        }

        return true;
    }

    private function moved(MpsseExchange $exchange): void
    {
        $exchange->deadline = microtime(true) + $exchange->patience;
    }

    /** Nothing of it may move any more: the memory it names is the caller's again once this returns. */
    private function lose(MpsseExchange $exchange): void
    {
        foreach (array_reverse($exchange->sending) as [$transfer]) {
            ftdi_transfer_data_cancel($transfer);
        }

        if (! is_null($exchange->reading)) {
            ftdi_transfer_data_cancel($exchange->reading);
        }

        [$exchange->sending, $exchange->reading, $exchange->unsent, $exchange->unread] = [[], null, [], []];
        $exchange->settle(false);
    }

    private function awaitedLength(MpsseExchange $exchange): int
    {
        return array_sum(array_map(fn (MpsseReply $reply): int => $reply->length, $exchange->awaited));
    }
}
