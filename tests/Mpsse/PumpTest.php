<?php

use Microscrap\ScrapyardFTDI\Mpsse\FtdiLink;
use Microscrap\ScrapyardFTDI\Mpsse\MpssePump;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseStream;
use Microscrap\ScrapyardFTDI\Tests\Fixtures\ScriptedMpsseLink;

it('runs a nested exclusive() of the turn\'s holder at once, on the main stack and in a fiber', function () {
    $loop = testLoop();
    $pump = new MpssePump($loop, new ScriptedMpsseLink);
    $gate = new ArrayObject(['open' => false]);
    $log = [];

    $main = $pump->exclusive(fn () => $pump->exclusive(fn (): string => 'inner'));

    $a = $loop->async(function () use ($pump, $loop, $gate, &$log) {
        $pump->exclusive(function () use ($pump, $loop, $gate, &$log) {
            $log[] = 'a1';
            $pump->exclusive(function () use (&$log) { $log[] = 'a2'; });
            $loop->until(fn (): bool => $gate['open']);
            $log[] = 'a3';
        });
    });
    $b = $loop->async(function () use ($pump, &$log) {
        $pump->exclusive(function () use (&$log) { $log[] = 'b'; });
    });
    $loop->at(0.01, fn () => $gate['open'] = true);

    $a->wait();
    $b->wait();

    expect($main)->toBe('inner')
        ->and($log)->toBe(['a1', 'a2', 'a3', 'b']);
});

it('lets a loop callback that needs the wire while the main stack waits for its turn ride that turn instead of deadlocking', function () {
    $loop = testLoop();
    $pump = new MpssePump($loop, new ScriptedMpsseLink);
    $gate = new ArrayObject(['open' => false]);
    $log = [];

    $fiber = $loop->async(function () use ($pump, $loop, $gate, &$log) {
        $pump->exclusive(function () use ($loop, $gate, &$log) {
            $loop->until(fn (): bool => $gate['open']);
            $log[] = 'fiber';
        });
    });
    $loop->at(0.005, function () use ($pump, &$log) {
        $pump->exclusive(function () use (&$log) { $log[] = 'callback'; });
    });
    $loop->at(0.01, fn () => $gate['open'] = true);

    $pump->exclusive(function () use (&$log) { $log[] = 'main'; });
    $fiber->wait();

    expect($log)->toBe(['fiber', 'callback', 'main'])
        ->and($pump->idle())->toBeTrue();
});

it('gives a stream time for every byte the engine clocks, replies included', function () {
    expect(FtdiLink::patience(1 << 20, 1_000_000))->toBeGreaterThan(1.0 + 8 * (1 << 20) / 1_000_000)   // the bits alone take 8.4 s
        ->and(FtdiLink::patience(100, 400_000))->toBeLessThan(1.01);
});

it('hands out replies as reads: neighbours for PHP share one, each address has its own', function () {
    $stream = new MpsseStream;

    foreach ([[1, 0], [2, 0], [3, 0x7000], [4, 0x8000], [5, 0]] as [$length, $into]) {
        $stream->expect($length, $into);
    }

    expect(array_map(fn (array $read): array => array_map(fn ($reply): int => $reply->length, $read), $stream->reads()))->toBe([[1, 2], [3], [4], [5]]);
});

it('never makes a part longer than one transfer', function () {
    $stream = (new MpsseStream)->append(str_repeat('a', 65_530))->append(str_repeat('b', 20))->appendFrom(0x7000, 9)->append('c');

    expect(array_map(MpsseStream::lengthOf(...), $stream->out))->toBe([65_536, 14, 9, 1])
        ->and($stream->length())->toBe(65_560);
});
