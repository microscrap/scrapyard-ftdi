<?php

use Microscrap\ScrapyardFTDI\FtdiBridge;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseEngine;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseMode;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseStream;
use Microscrap\ScrapyardFTDI\Tests\Fixtures\ScriptedMpsseLink;
use Microscrap\ScrapyardFTDI\Tests\Fixtures\ScriptedSerialLink;
use Microscrap\ScrapyardFTDI\UART\FtdiUARTTransport;
use Voyager\Contracts\IOPools\Loop as LoopInterface;
use Voyager\Contracts\IOPools\MailHandler;
use Voyager\IOPools\EventLoop;
use Voyager\IOPools\LoopWaiter;
use Voyager\IOPools\PromiseEngines\GuzzlePromiseEngine;
use Voyager\IOPools\ResourceRegistry;
use Voyager\IOPools\Waiter\StreamSelectWaiterBackend;

/** A loop on the select backend, polling at most every $pace_ms, handing its mail to $mail when given. */
function testLoop(?MailHandler $mail = null, int $pace_ms = 16): EventLoop
{
    $registry = new ResourceRegistry;

    return new EventLoop($registry, new LoopWaiter($registry, new StreamSelectWaiterBackend, $pace_ms * 1_000_000), new GuzzlePromiseEngine, $mail);
}

/**
 * Runs $loop until $done holds, or $deadline_s has passed, then calls $stop, which leaves the loop no work. A test
 * waits on what it expects rather than on a moment, so a slow machine only takes longer. run() is used because it
 * hands mail off, which the quiet turns of until() do not.
 */
function runUntil(EventLoop $loop, Closure $done, Closure $stop, float $deadline_s = 2.0): void
{
    $deadline = hrtime(true) + (int) round($deadline_s * 1e9);
    $checker = null;
    $checker = $loop->every(0.001, function () use (&$checker, $done, $stop, $deadline): void {
        if ($done() || hrtime(true) > $deadline) {
            $checker->cancel();
            $stop();
        }
    }, 'test.run-until');

    $loop->run();
}

/** @return array{MpsseEngine, ScriptedMpsseLink} an engine on a scripted link, at 1 MHz */
function scriptedEngine(MpsseMode $mode = MpsseMode::SPI_0): array
{
    $link = new ScriptedMpsseLink;

    return [new MpsseEngine($link, $mode, 1_000_000), $link];
}

/**
 * What $stream does on the wire, in order. Runs of the same pin levels count once.
 * - 'clock N'       the divisor
 * - 'D xxxxxxxx'    D7 to D0: the level, or z where the engine does not drive it
 * - 'C xxxxxxxx'    the same for C7 to C0
 * - 'out …', 'in N', 'both …', 'bit out x', 'bit in'    data, as hex
 *
 * @return list<string>
 */
function wire(MpsseStream $stream): array
{
    $bytes = implode('', array_map(fn (string|array $part): string => is_string($part) ? $part : str_repeat('@', $part[1]), $stream->out));
    $log = [];

    for ($i = 0; $i < strlen($bytes);) {
        $op = ord($bytes[$i]);
        $length = in_array($op & ~MPSSE_LSB, [0x10, 0x11, 0x20, 0x24, 0x31, 0x34], true) ? unpack('v', $bytes, $i + 1)[1] + 1 : 0;

        [$entry, $size] = match (true) {
            $op === SET_BITS_LOW, $op === SET_BITS_HIGH => [($op === SET_BITS_LOW ? 'D ' : 'C ').pinPicture(ord($bytes[$i + 1]), ord($bytes[$i + 2])), 3],
            $op === TCK_DIVISOR => ['clock '.unpack('v', $bytes, $i + 1)[1], 3],
            $op === 0x13 => ['bit out '.(ord($bytes[$i + 2]) >> 7), 3],
            $op === 0x22 => ['bit in', 2],
            $length > 0 && ($op & MPSSE_DO_WRITE) === 0 => ["in {$length}", 3],
            $length > 0 => [(($op & MPSSE_DO_READ) === 0 ? 'out ' : 'both ').bin2hex(substr($bytes, $i + 3, $length)), 3 + $length],
            in_array($op, [GET_BITS_LOW, GET_BITS_HIGH, SEND_IMMEDIATE, DIS_DIV_5, DIS_ADAPTIVE, EN_3_PHASE, DIS_3_PHASE, LOOPBACK_START, LOOPBACK_END], true) => [null, 1],
            default => throw new RuntimeException(sprintf('Unexpected MPSSE opcode 0x%02X at byte %d', $op, $i)),
        };

        if (! is_null($entry) && $entry !== ($log[array_key_last($log) ?? 0] ?? null)) {
            $log[] = $entry;
        }

        $i += $size;
    }

    return $log;
}

function pinPicture(int $levels, int $outputs): string
{
    return implode('', array_map(fn (int $bit): string => ($outputs >> $bit & 1) === 0 ? 'z' : (string) ($levels >> $bit & 1), range(7, 0)));
}

/**
 * A UART port on a scripted FT232H, bound to $loop when given.
 * @return array{FtdiUARTTransport, ScriptedSerialLink}
 */
function scriptedUart(?LoopInterface $loop = null): array
{
    $link = new ScriptedSerialLink;
    $port = new FtdiUARTTransport('ft232h', 115_200, $link, 'ft232h');

    if (! is_null($loop)) {
        $port->resolvesLoopWith(fn (): LoopInterface => $loop);
    }

    return [$port, $link];
}

/** FtdiBridge keeps its claims for the life of the process: every test that opens a board starts and ends with none. */
function forgetBridges(): void
{
    (new ReflectionProperty(FtdiBridge::class, 'modes'))->setValue(null, []);
}
