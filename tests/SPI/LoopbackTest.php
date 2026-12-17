<?php

use GeneralPurposeIO\Contracts\NutsAndBolts\Transaction;
use GeneralPurposeIO\Contracts\SPI\SPIEndianness;
use GeneralPurposeIO\Contracts\SPI\SPIMode;
use GeneralPurposeIO\NutsAndBolts\TransactionJob;
use Microscrap\ScrapyardFTDI\Digital\MpsseDigitalIOConnectionDriver;
use Microscrap\ScrapyardFTDI\SPI\MpsseSPIConnectionDriver;
use Microscrap\ScrapyardFTDI\SPI\MpsseSPITransport;
use Voyager\Contracts\IOPools\Loop as LoopInterface;

/**
 * C0 as the chip select of the board named by SCRAPYARD_FTDI ("ft232h"), with the engine feeding its own output back
 * in. Nothing may be wired to C0 or C1. D4-D7 are driven too: D4 high, the others low.
 */
function loopedBoard(?callable $configure = null, ?LoopInterface $loop = null): MpsseSPITransport
{
    $board = getenv('SCRAPYARD_FTDI');

    if ($board === false || $board === '') {
        test()->markTestSkipped('set SCRAPYARD_FTDI, such as ft232h, to run this on a real board with nothing wired to C0 and C1');
    }

    test()->digital = new MpsseDigitalIOConnectionDriver;
    $driver = test()->driver = new MpsseSPIConnectionDriver(test()->digital);

    if (! is_null($loop)) {
        $driver->resolvesLoopWith(fn (): LoopInterface => $loop);
    }

    test()->board = $board;
    $factory = $driver->connectTo($board)->speed(30_000_000)->loopback();
    $configure && $configure($factory);
    $factory->register();

    return $driver->device($board, 4);
}

afterEach(function () {
    if (isset($this->board) && $this->driver->connections->has($this->board)) {
        $this->driver->disconnect($this->board);
    }
});

it('carries bytes from PHP and from memory out, and back into both, with a pin moved between them', function () {
    $slave = loopedBoard();
    $pin = $this->digital->output($this->board, 5);
    $length = 300_000;
    $picture = random_bytes($length);
    [$from, $into] = [posi_mem_alloc($length), posi_mem_alloc($length + 8)];
    posi_mem_write($from, $picture);
    posi_mem_write($into, str_repeat("\xEE", $length + 8));

    $outcome = $slave->transact((new Transaction)
        ->exchange("\xDE\xAD\xBE\xEF")
        ->line($pin, true)
        ->exchangeInto($from, $into, $length)
        ->wait(1_000)
        ->exchange("\x01"));
    $came_back = posi_mem_read($into, $length + 8);
    posi_mem_free($from);
    posi_mem_free($into);

    expect($outcome->completed)->toBeTrue()
        ->and($outcome->reads)->toBe(["\xDE\xAD\xBE\xEF", "\x01"])
        ->and($came_back === $picture.str_repeat("\xEE", 8))->toBeTrue()
        ->and($pin->read())->toBeTrue()
        ->and($pin->write(false))->toBeTrue();
});

it('brings every mode and both bit orders back as sent', function (SPIMode $mode, SPIEndianness $order) {
    $slave = loopedBoard(fn ($factory) => $factory->mode($mode)->endianness($order));

    expect($slave->transfer("\x01\x80\xF0\xA5"))->toBe([0x01, 0x80, 0xF0, 0xA5]);
})->with(SPIMode::cases())->with(SPIEndianness::cases());

it('runs an offloaded transaction while the loop turns', function () {
    $loop = testLoop();
    $slave = loopedBoard(fn ($factory) => $factory->speed(6_000_000), $loop);
    $length = 300_000;                                              // 0.4 s of clock
    $picture = random_bytes($length);
    [$from, $into] = [posi_mem_alloc($length), posi_mem_alloc($length)];
    posi_mem_write($from, $picture);
    $ticks = 0;
    $loop->every(0.005, function () use (&$ticks): void {
        $ticks++;
    }, 'test.ticks');

    $outcome = $slave->via()->run(TransactionJob::here((new Transaction)->exchangeInto($from, $into, $length)))->wait();
    $came_back = posi_mem_read($into, $length);
    posi_mem_free($from);
    posi_mem_free($into);

    expect($outcome->completed)->toBeTrue()
        ->and($came_back === $picture)->toBeTrue()
        ->and($ticks)->toBeGreaterThan(10);
});

it('opens the board again after disconnect()', function () {
    loopedBoard();
    $this->driver->disconnect($this->board);

    expect(loopedBoard()->transfer("\x5A"))->toBe([0x5A]);
});
