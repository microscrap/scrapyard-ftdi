<?php

use GeneralPurposeIO\Contracts\Digital\DigitalIOException;
use GeneralPurposeIO\Contracts\Digital\SignalEdge;
use Microscrap\ScrapyardFTDI\Digital\MpsseDigitalInputTransport;
use Microscrap\ScrapyardFTDI\Tests\Fixtures\ScriptedMpsseDigitalInputTransport;
use Voyager\Contracts\IOPools\Loop;
use Voyager\Contracts\IOPools\MailHandler;
use Voyager\IOPools\EventLoop;
use Voyager\IOPools\LoopWaiter;
use Voyager\IOPools\PromiseEngines\GuzzlePromiseEngine;
use Voyager\IOPools\ResourceRegistry;
use Voyager\IOPools\Timers\Timer;
use Voyager\IOPools\Waiter\StreamSelectWaiterBackend;

function scriptedPin(array $levels, ?Loop $loop = null): ScriptedMpsseDigitalInputTransport
{
    $pin = (new ScriptedMpsseDigitalInputTransport(5, scriptedEngine()[0]))->boundTo('ft232h');
    $pin->levels = $levels;

    return is_null($loop) ? $pin : $pin->resolvesLoopWith(fn (): Loop => $loop);
}

function mailRecorder(): MailHandler
{
    return new class implements MailHandler {
        /** @var list<object> */
        public array $events = [];

        public function handOff(array $mail, Loop $loop): void
        {
            foreach ($mail as $event) {
                $this->events[] = $event;
            }
        }
    };
}

it('throws when the board does not answer a pin read', function () {
    [$engine, $link] = scriptedEngine();
    $link->replies = [false];
    $pin = (new MpsseDigitalInputTransport(5, $engine))->boundTo('ft232h');

    expect(fn () => $pin->read())->toThrow(DigitalIOException::class, 'did not answer');
});

it('a blocking listen(-1) waits for a level change', function () {
    $pin = scriptedPin([false, false, false, true]);

    $edge = $pin->listen(-1, true, true);

    expect($edge->edge)->toBe(SignalEdge::RISING)
        ->and($edge->device)->toBe('ft232h')
        ->and($edge->pin)->toBe(5)
        ->and($edge->seqno)->toBe(1);
});

it('a blocking listen() with a timeout returns null when the level holds', function () {
    $pin = scriptedPin([true])->pollEvery(2);

    $start = microtime(true);

    expect($pin->listen(20, true, true))->toBeNull()
        ->and(microtime(true) - $start)->toBeGreaterThanOrEqual(0.019);
});

it('read() between samples never hides an edge', function () {
    $pin = scriptedPin([false, true, true]);

    $pin->pollEdges(true, true);
    $pin->read();

    expect($pin->pollEdges(true, true))->toHaveCount(1);
});

it('a watched pin is sampled every pollEvery() ms and mails each change', function () {
    $mail = mailRecorder();
    $loop = testLoop($mail);
    $pin = scriptedPin([false, false, true, true, false], $loop)->pollEvery(2);

    $pin->watch();
    runUntil($loop, fn (): bool => count($mail->events) >= 2, fn () => $pin->unwatch());

    expect(array_map(fn ($e) => $e->edge, $mail->events))->toBe([SignalEdge::RISING, SignalEdge::FALLING])
        ->and(array_map(fn ($e) => $e->name(), $mail->events))->toBe(['gpio.edge.ft232h.5', 'gpio.edge.ft232h.5']);
});

it('pollEvery() retimes a pin already on the loop', function () {
    $registry = new ResourceRegistry;
    $loop = new class($registry, new LoopWaiter($registry, new StreamSelectWaiterBackend, 16_000_000), new GuzzlePromiseEngine) extends EventLoop {
        /** @var list<float> the interval of each repeating timer the loop was given, in order */
        public array $intervals = [];

        public function every(float $interval_s, callable $fire, string $name): Timer
        {
            $this->intervals[] = $interval_s;

            return parent::every($interval_s, $fire, $name);
        }
    };
    $pin = scriptedPin([false], $loop)->pollEvery(50);

    $pin->watch();
    $pin->pollEvery(2);
    $pin->unwatch();

    expect($loop->intervals)->toBe([0.05, 0.002])
        ->and($loop->registry->hasWork())->toBeFalse();
});

it('listen() under a loop is paced by pollEvery(), not by its timeout', function () {
    $loop = testLoop();
    $pin = scriptedPin([false, false, true], $loop)->pollEvery(2);

    $edge = $pin->listen(1000, true, true);

    expect($edge?->edge)->toBe(SignalEdge::RISING)
        ->and($pin->samples)->toBe(3);
});
