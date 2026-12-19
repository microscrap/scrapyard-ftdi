<?php

use GeneralPurposeIO\Contracts\Digital\DigitalIOException;
use GeneralPurposeIO\Contracts\NutsAndBolts\Transaction;
use GeneralPurposeIO\Contracts\SPI\SPIException;
use GeneralPurposeIO\NutsAndBolts\TransactionJob;
use GeneralPurposeIO\NutsAndBolts\TransactionRunner;
use Microscrap\ScrapyardFTDI\Digital\MpsseDigitalIOConnectionDriver;
use Microscrap\ScrapyardFTDI\Digital\MpsseDigitalOutputTransport;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseEngine;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseMode;
use Microscrap\ScrapyardFTDI\SPI\MpsseSPIConnectionDriver;
use Microscrap\ScrapyardFTDI\SPI\MpsseSPITransport;
use Microscrap\ScrapyardFTDI\Tests\Fixtures\LoggedLine;
use Microscrap\ScrapyardFTDI\Tests\Fixtures\ScriptedMpsseLink;
use Voyager\Contracts\IOPools\Loop as LoopInterface;

beforeEach(fn () => forgetBridges());
afterEach(fn () => forgetBridges());

/** @return array{MpsseSPIConnectionDriver, MpsseDigitalIOConnectionDriver, ScriptedMpsseLink} a board opened for SPI, with nothing sent yet that a test would see */
function spiBoard(MpsseMode $mode = MpsseMode::SPI_0, ?LoopInterface $loop = null): array
{
    [$engine, $link] = scriptedEngine($mode);
    $digital = new MpsseDigitalIOConnectionDriver;
    $driver = new MpsseSPIConnectionDriver($digital);

    if (! is_null($loop)) {
        $driver->resolvesLoopWith(fn (): LoopInterface => $loop);
    }

    $driver->register('ft232h', $engine);

    return [$driver, $digital, $link];
}

/** The slave on D4, once its own set-up is out of the log. */
function slaveOn(MpsseSPIConnectionDriver $driver, ScriptedMpsseLink $link, int $chip_select = 0): MpsseSPITransport
{
    $slave = $driver->device('ft232h', $chip_select);
    $link->sent = [];

    return $slave;
}

it('leaves every pin undriven when the bus registers, and brings a chip select up high when a slave claims it', function () {
    [$driver, , $link] = spiBoard();

    expect(array_slice(wire($link->sent[0]), -2))->toBe(['D zzzz1z00', 'C zzzzzzzz']);

    $link->sent = [];
    $driver->device('ft232h', 4);

    expect(array_map(wire(...), $link->sent))->toBe([['C zzzzzzz1']]);
});

it('sends a call as one stream: chip select down, the data, chip select up', function () {
    [$driver, , $link] = spiBoard();
    $flash = slaveOn($driver, $link);
    $link->replies = ["\xEF\x40\x17"];

    expect($flash->writeRead([0x9F], 3))->toBe([0xEF, 0x40, 0x17])
        ->and($link->sent)->toHaveCount(1)
        ->and(wire($link->sent[0]))->toBe(['D zzz01z00', 'out 9f', 'in 3', 'D zzz11z00']);
});

it('opens and ends a selection with one clock edge in the modes that idle at the other level, chip select up first', function (MpsseMode $mode, array $wire) {
    [$driver, , $link] = spiBoard($mode);
    $sensor = slaveOn($driver, $link, 4);
    $sensor->write([0x2D]);

    expect(wire($link->sent[0]))->toBe($wire);
})->with([
    'mode 0' => [MpsseMode::SPI_0, ['C zzzzzzz0', 'out 2d', 'C zzzzzzz1']],
    'mode 1' => [MpsseMode::SPI_1, ['C zzzzzzz0', 'D zzzz1z01', 'out 2d', 'C zzzzzzz1', 'D zzzz1z00']],
    'mode 2' => [MpsseMode::SPI_2, ['C zzzzzzz0', 'out 2d', 'C zzzzzzz1']],
    'mode 3' => [MpsseMode::SPI_3, ['C zzzzzzz0', 'D zzzz1z00', 'out 2d', 'C zzzzzzz1', 'D zzzz1z01']],
]);

it('sends a display\'s command, its data pin and its pixels from memory as one stream', function () {
    [$driver, $digital, $link] = spiBoard();
    $panel = slaveOn($driver, $link);
    $dc = $digital->output('ft232h', 1);
    $link->sent = [];

    $outcome = TransactionRunner::run($panel, (new Transaction)
        ->line($dc, false)->write("\x2C")
        ->line($dc, true)->writeFrom(0x7000, 70_000));

    expect($outcome->completed)->toBeTrue()
        ->and($link->sent)->toHaveCount(1)
        ->and(array_filter($link->sent[0]->out, is_array(...)))->toBe([1 => [0x7000, 64_512], 3 => [0x7000 + 64_512, 5_488]])
        ->and(array_slice(wire($link->sent[0]), 0, 4))->toBe(['D zz011z00', 'D zz001z00', 'out 2c', 'D zz101z00'])
        ->and(array_slice(wire($link->sent[0]), -1))->toBe(['D zz111z00']);
});

it('keeps the bytes of each read apart, and releases chip select where the transaction says', function () {
    [$driver, , $link] = spiBoard();
    $flash = slaveOn($driver, $link);
    $link->replies = ["\x01\x02\x03\x04"];

    $outcome = $flash->transact((new Transaction)->read(1)->readInto(0x7000, 1)->release()->exchange("\xAA\xBB"));

    expect($outcome->reads)->toBe(["\x01", "\x03\x04"])
        ->and(wire($link->sent[0]))->toBe(['D zzz01z00', 'in 1', 'D zzz11z00', 'D zzz01z00', 'both aabb', 'D zzz11z00']);
});

it('has run everything before a pause or a pin another driver holds, and keeps chip select down across them', function () {
    [$driver, , $link] = spiBoard();
    $panel = slaveOn($driver, $link);
    $seen = [];
    $reset = new LoggedLine(function (bool $level) use ($link, &$seen): void {
        $seen[] = [$level, count($link->sent)];
    });

    $from = hrtime(true);
    $outcome = $panel->transact((new Transaction)->write("\x01")->line($reset, true)->write("\x02")->wait(5_000)->write("\x03"));

    expect($outcome->completed)->toBeTrue()
        ->and(hrtime(true) - $from)->toBeGreaterThan(5_000_000)
        ->and($seen)->toBe([[true, 1]])
        ->and(array_map(wire(...), $link->sent))->toBe([['D zzz01z00', 'out 01'], ['out 02'], ['out 03', 'D zzz11z00']]);
});

it('names the first segment of the stream that was lost, starts the engine afresh and leaves chip select high', function () {
    [$driver, , $link] = spiBoard();
    $flash = slaveOn($driver, $link)->speed(2_000_000);
    $link->replies = ["\xAB", false];

    $outcome = $flash->transact((new Transaction)->read(1)->wait(1)->write("\x06")->write("\x07"));
    $last = wire($link->sent[2]);

    expect([$outcome->completed, $outcome->failed_at, $outcome->reads])->toBe([false, 2, ["\xAB"]])
        ->and($link->restarts)->toBe(1)
        ->and($last)->toBe(['clock 14', 'D zzz11z00', 'C zzzzzzzz'])            // the set-up again, with the clock and pins as they were to be
        ->and($flash->write([0x04]))->toBe(1);
});

it('raises chip select again when a pin throws halfway through', function () {
    [$driver, , $link] = spiBoard();
    $panel = slaveOn($driver, $link);
    $reset = new LoggedLine(fn () => throw new RuntimeException('no such pin'));

    expect(fn () => $panel->transact((new Transaction)->write("\x01")->line($reset, true)->write("\x02")))->toThrow(RuntimeException::class, 'no such pin')
        ->and(array_map(wire(...), $link->sent))->toBe([['D zzz01z00', 'out 01'], ['D zzz11z00']]);
});

it('refuses a closed pin before anything is sent', function () {
    [$driver, $digital, $link] = spiBoard();
    $panel = slaveOn($driver, $link);
    $dc = $digital->output('ft232h', 1);
    $dc->close();
    $link->sent = [];

    expect(fn () => $panel->transact((new Transaction)->write("\x01")->line($dc, true)))->toThrow(DigitalIOException::class, 'closed')
        ->and($link->sent)->toBe([]);
});

it('gives each slave its own clock, and sends the divisor only when it changes', function () {
    [$driver, , $link] = spiBoard();
    $fast = $driver->device('ft232h', 0)->speed(30_000_000);
    $slow = slaveOn($driver, $link, 4);

    foreach ([$fast, $fast, $slow] as $slave) {
        $slave->write([0x00]);
    }

    expect(array_map(fn ($stream): string => wire($stream)[0], $link->sent))->toBe(['clock 0', 'D zzz01z00', 'clock 29']);
});

it('never runs a clock faster than asked', function () {
    [$engine] = scriptedEngine();

    expect($engine->clockFor(10_000_000))->toBe(10_000_000.0)
        ->and($engine->clockFor(7_000_000))->toBe(6_000_000.0)
        ->and($engine->clockFor(90_000_000))->toBe(30_000_000.0);
});

it('holds chip select and one turn for a select() in a job fiber, nobody in between', function () {
    $loop = testLoop();
    [$driver, , $link] = spiBoard(loop: $loop);
    $flash = $driver->device('ft232h', 0);
    $other = $driver->device('ft232h', 4);
    $flash->handle()->rideOn($loop);
    $link->sent = [];
    $gate = new ArrayObject(['open' => false]);
    $link->replies = ['', "\xEF\x40\x17"];

    $held = $loop->async(fn () => $flash->select(function (MpsseSPITransport $f) use ($loop, $gate): array {
        $f->write([0x9F]);
        $loop->until(fn (): bool => $gate['open']);

        return $f->read(3);
    }));
    $cut_in = $loop->async(fn () => $other->write([0x55]));
    $loop->at(0.01, fn () => $gate['open'] = true);

    expect($held->wait())->toBe([0xEF, 0x40, 0x17]);

    $cut_in->wait();

    expect(array_map(wire(...), $link->sent))->toBe([
        ['D zzz01z00', 'out 9f'],
        ['in 3'],
        ['D zzz11z00'],
        ['C zzzzzzz0', 'out 55', 'C zzzzzzz1'],
    ]);
});

it('raises chip select after a select() body in a job fiber throws', function () {
    $loop = testLoop();
    [$driver, , $link] = spiBoard(loop: $loop);
    $flash = slaveOn($driver, $link);
    $flash->handle()->rideOn($loop);

    $task = $loop->async(fn () => $flash->select(function (MpsseSPITransport $f): never {
        $f->write([0x9F]);

        throw new RuntimeException('chip said no');
    }));

    expect(fn () => $task->wait())->toThrow(RuntimeException::class, 'chip said no')
        ->and(wire($link->sent[1]))->toBe(['D zzz11z00']);
});

it('runs an offloaded transaction in a loop fiber, pins and pauses included, while the loop turns', function () {
    $loop = testLoop();
    [$driver, $digital, $link] = spiBoard(loop: $loop);
    $panel = slaveOn($driver, $link);
    $dc = $digital->output('ft232h', 1);
    $link->sent = [];
    $ticks = 0;
    $loop->every(0.001, function () use (&$ticks): void {
        $ticks++;
    }, 'test.ticks');

    $outcome = $panel->via()->run(TransactionJob::here((new Transaction)->line($dc, false)->write("\x11")->wait(20_000)->write("\x29")))->wait();

    expect($outcome->completed)->toBeTrue()
        ->and($link->sent)->toHaveCount(2)
        ->and($ticks)->toBeGreaterThan(0);   // the loop's own timer fired during the 20 ms pause, however slow the machine
});

it('refuses a worker pool, a pin that is no chip select, and a board open for pins', function () {
    $loop = testLoop();
    [$driver, $digital, $link] = spiBoard(loop: $loop);

    expect(fn () => $driver->device('ft232h', 0)->via('pool')->write([1]))->toThrow(SPIException::class, 'USB pump')
        ->and(fn () => $driver->device('ft232h', 12))->toThrow(SPIException::class, 'cannot be a chip select');

    $driver->disconnect('ft232h');

    expect($link->closed)->toBeTrue();

    $digital->register('ft232h', scriptedEngine(MpsseMode::PINS)[0]);

    expect(fn () => $driver->connectTo('ft232h'))->toThrow(SPIException::class, 'already open');
});
