<?php

use GeneralPurposeIO\Contracts\I2C\I2CException;
use GeneralPurposeIO\Contracts\NutsAndBolts\Transaction;
use Microscrap\ScrapyardFTDI\Digital\MpsseDigitalIOConnectionDriver;
use Microscrap\ScrapyardFTDI\I2C\MpsseI2CConnectionDriver;
use Microscrap\ScrapyardFTDI\I2C\MpsseI2CTransport;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseMode;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseStream;
use Microscrap\ScrapyardFTDI\Tests\Fixtures\ScriptedMpsseLink;

/** @return array{MpsseI2CTransport, ScriptedMpsseLink} the chip at 0x53 */
function i2cSlave(): array
{
    [$engine, $link] = scriptedEngine(MpsseMode::I2C);

    return [new MpsseI2CTransport(0x53, $engine), $link];
}

/**
 * $stream as an I2C trace: S, Sr and P for the bus conditions, a byte out as hex, '<' for a byte in, then A or N for
 * an acknowledge the engine sends and '?' for one it reads. Throws when a byte is clocked with a line at a wrong level.
 */
function trace(MpsseStream $stream, bool $open = false): string
{
    $trace = [];
    $before = null;

    foreach (wire($stream) as $step) {
        if (str_starts_with($step, 'D ')) {
            [$data, $clock] = [$step[8], $step[9]];

            if (! is_null($before) && $before[1] === '1' && $clock === '1' && $before[0] !== $data) {
                $trace[] = $data === '1' ? 'P' : ($open ? 'Sr' : 'S');
                $open = $data !== '1';
            }

            $before = [$data, $clock];

            continue;
        }

        if ($before[1] !== '0' || (str_contains($step, 'in') !== ($before[0] === 'z'))) {
            throw new RuntimeException("'{$step}' with data {$before[0]} and clock {$before[1]}");
        }

        $trace[] = match (true) {
            str_starts_with($step, 'out ') => substr($step, 4),
            $step === 'in 1' => '<',
            $step === 'bit in' => '?',
            default => $step === 'bit out 1' ? 'N' : 'A',
        };
    }

    return implode(' ', $trace);
}

it('reads a register with a repeated START, acknowledging every byte but the last', function () {
    [$adxl, $link] = i2cSlave();
    $link->replies = ["\x00\x00", "\x00\xE5\x01\x02"];

    expect($adxl->writeRead([0x00], 3))->toBe([0xE5, 0x01, 0x02])
        ->and($link->sent)->toHaveCount(2)
        ->and(trace($link->sent[0]))->toBe('S a6 ? 00 ?')
        ->and(trace($link->sent[1], open: true))->toBe('Sr a7 ? < A < A < N P');
});

it('stops before the repeated START when the chip refuses a byte', function () {
    [$adxl, $link] = i2cSlave();
    $link->replies = ["\x00\x01"];

    expect($adxl->writeRead([0x00], 1))->toBeFalse()
        ->and($link->sent)->toHaveCount(2)
        ->and(trace($link->sent[1], open: true))->toBe('P');
});

it('answers -1 for a write nobody acknowledged, with its STOP sent', function () {
    [$adxl, $link] = i2cSlave();
    $link->replies = ["\x01\x01\x01"];

    expect($adxl->write([0x2D, 0x08]))->toBe(-1)
        ->and(trace($link->sent[0]))->toBe('S a6 ? 2d ? 08 ? P')
        ->and($link->sent)->toHaveCount(1);
});

it('probes with an empty write', function () {
    [$adxl, $link] = i2cSlave();
    $link->replies = ["\x00", "\x01"];

    expect([$adxl->probe(), $adxl->probe()])->toBe([true, false])
        ->and(trace($link->sent[0]))->toBe('S a6 ? P');
});

it('sends a lead and memory as one message, the memory from its address', function () {
    [$oled, $link] = i2cSlave();

    expect($oled->writeLeadFrom("\x40", [[0x7000, 2]]))->toBe(3)
        ->and(trace($link->sent[0]))->toBe('S a6 ? 40 ? 40 ? 40 ? P')                                         // 40 is also '@', a memory byte's stand-in
        ->and(array_values(array_filter($link->sent[0]->out, is_array(...))))->toBe([[0x7000, 1], [0x7001, 1]]);
});

it('cuts a transaction into groups, and lets one read go partly to PHP and partly to memory', function () {
    [$chip, $link] = i2cSlave();
    $link->replies = ["\x00\x00", "\x00\x11\x22\x33"];

    $outcome = $chip->transact((new Transaction)->write("\x32")->read(1)->readInto(0x7000, 1)->read(1)->release()->write("\x2D")->wait(1)->write("\x2E"));

    expect($outcome->completed)->toBeTrue()
        ->and($outcome->reads)->toBe(["\x11", "\x33"])
        ->and(array_map(trace(...), array_slice($link->sent, 2)))->toBe(['S a6 ? 2d ? P', 'S a6 ? 2e ? P'])
        ->and(trace($link->sent[1], open: true))->toBe('Sr a7 ? < A < A < N P');
});

it('names the first segment of the group the chip refused, and keeps what came in before it', function () {
    [$chip, $link] = i2cSlave();
    $link->replies = ["\x00\x7F", "\x00\x01"];

    $outcome = $chip->transact((new Transaction)->read(1)->release()->write("\x2D")->write("\x08"));

    expect([$outcome->completed, $outcome->failed_at, $outcome->reads])->toBe([false, 2, ["\x7F"]]);
});

it('puts each chunk of a bulk write behind its own START, with one STOP', function () {
    [$chip, $link] = i2cSlave();

    expect($chip->bulkWrite([[0x01], [0x02, 0x03]]))->toBe([1, 2])
        ->and(trace($link->sent[0]))->toBe('S a6 ? 01 ?')
        ->and(trace($link->sent[1], open: true))->toBe('Sr a6 ? 02 ? 03 ? P');
});

it('holds each START and STOP level for half a clock period', function () {
    [$engine, $link] = scriptedEngine(MpsseMode::I2C);
    $engine->i2cStart($stream = new MpsseStream);

    // 1 MHz: half a period is 500 ns, three pin commands of 200 ns; a START is two levels
    expect(strlen($stream->out[0]))->toBe(2 * 3 * 3);
});

it('refuses a message over 8192 bytes, and a board open for pins', function () {
    [$chip, $link] = i2cSlave();

    expect(fn () => $chip->write(str_repeat("\0", 8193)))->toThrow(I2CException::class, '8193')
        ->and($link->sent)->toBe([]);

    $digital = new MpsseDigitalIOConnectionDriver;
    $digital->register('ft232h', scriptedEngine(MpsseMode::PINS)[0]);

    try {
        expect(fn () => (new MpsseI2CConnectionDriver($digital))->connectTo('ft232h'))->toThrow(I2CException::class, 'already open');
    } finally {
        forgetBridges();
    }
});
