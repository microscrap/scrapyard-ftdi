<?php

namespace Microscrap\ScrapyardFTDI\Mpsse;

use Closure;
use Fiber;
use Ftdi\FtdiVendorId;
use Voyager\Contracts\IOPools\Loop as LoopInterface;

/**
 * One FTDI interface running its MPSSE engine, shared by the I2C or SPI slaves and the pins on it. Its methods add
 * commands to a stream; send() carries the stream and returns once the engine has run all of it. The engine keeps the
 * level and direction of every pin as the commands recorded so far leave them, so a stream is built and sent inside
 * one turn(). D0 is the clock, D1 and D2 data out and in, D3 stays high; pins 0-3 are D4-D7 and 4-11 are C0-C7.
 */
final class MpsseEngine
{
    /** The level of D0-D7 in the low byte and C0-C7 in the high one. */
    private int $levels;

    /**
     * Which of them the engine drives, in the same bits: the clock, data out and D3 from the start. Pins 0-11 are
     * inputs until claimed, so a chip's output wired to one is never driven against.
     */
    private int $outputs = 0x000B;

    /** The clock divider the recorded commands leave set. */
    private int $divisor;

    private ?MpssePump $pump = null;

    public function __construct(
        private readonly MpsseLink $link,
        public readonly MpsseMode $mode,
        /** The connection's clock in Hz, as asked for. */
        public readonly int $hz,
        private readonly bool $lsb_first = false,
        private readonly bool $loopback = false,
    ) {
        $this->levels = MpsseLine::PARKED->value
            | ($mode->clockIdlesHigh() ? MpsseLine::CLOCK->value : 0)
            | ($mode === MpsseMode::I2C ? MpsseLine::DATA_OUT->value | MpsseLine::DATA_IN->value : 0);
        $this->divisor = $this->divisorFor($hz);
    }

    /**
     * Opens $device and sets its engine up. $loopback feeds data out back into data in, inside the chip.
     *
     * @param  string|null  $error  why it did not open
     */
    public static function open(MpsseDevice $device, MpsseMode $mode, int $hz, bool $lsb_first = false, bool $loopback = false, ?string &$error = null): ?self
    {
        $context = ftdi_new();

        if (is_null($context)) {
            $error = 'libftdi could not make a context.';

            return null;
        }

        $opened = ftdi_set_interface($context, $device->interface()) === 0
            && ftdi_usb_open_desc_index($context, FtdiVendorId::FTDI->value, $device->product()->value, '', '', 0) === 0
            && ftdi_usb_reset($context) === 0
            && ftdi_set_latency_timer($context, 1) === 0
            && ftdi_write_data_set_chunksize($context, MpsseLimit::TRANSFER->value) === 0
            && ftdi_read_data_set_chunksize($context, MpsseLimit::TRANSFER->value) === 0;

        if (! $opened) {
            $error = ftdi_get_error_string($context);
            ftdi_usb_close($context);
            ftdi_free($context);

            return null;
        }

        ftdi_set_timeouts($context, 0, 0);          // a transfer ends when it is done or cancelled; the link keeps the time

        $engine = new self(new FtdiLink($context), $mode, $hz, $lsb_first, $loopback);

        if (! $engine->restart()) {
            $error = 'The MPSSE engine did not answer.';
            $engine->close();

            return null;
        }

        return $engine;
    }

    /** From now on every exchange takes its turn on $loop's pump, and a fiber's lets the loop turn. */
    public function rideOn(LoopInterface $loop): void
    {
        $this->pump ??= new MpssePump($loop, $this->link);
    }

    /** Runs $body with the engine held: nobody else's streams go out until it returns. */
    public function turn(Closure $body): mixed
    {
        return is_null($this->pump) ? $body() : $this->pump->exclusive($body);
    }

    /**
     * Inside turn(): carries $stream and returns once the engine has run it, its replies filled in. False when it was
     * lost on the way: the engine is started afresh by then, with every pin as the recorded commands left it.
     */
    public function send(MpsseStream $stream): bool
    {
        if ($stream->isEmpty()) {
            return true;
        }

        if ($stream->replies === []) {
            $stream->append(chr(GET_BITS_LOW))->expect(1);          // its answer says everything before it has run
        }

        if ($this->carry($stream->append(chr(SEND_IMMEDIATE)))) {
            return true;
        }

        $this->restart();

        return false;
    }

    /** Inside turn(): at least $microseconds pass; in a fiber the loop turns meanwhile. */
    public function pause(int $microseconds): void
    {
        $this->pumped() ? $this->pump->pause($microseconds) : usleep($microseconds);
    }

    public function close(): void
    {
        $this->pump?->quiesce();
        $this->pump = null;
        $this->link->close();
    }

    /** The clock the engine runs at when asked for $hz: the fastest it has that is not faster than that. */
    public function clockFor(int $hz): float
    {
        return $this->clockOf($this->divisorFor($hz));
    }

    public function clock(MpsseStream $stream, int $hz): void
    {
        $divisor = $this->divisorFor($hz);

        if ($divisor !== $this->divisor) {
            $this->divisor = $divisor;
            $stream->append($this->divisorCommand());
        }
    }

    public function level(MpsseStream $stream, int $pin, bool $high): void
    {
        $this->set(1 << ($pin + 4), $high);
        $stream->append($pin < 4 ? $this->lowByte() : $this->highByte());
    }

    public function direction(MpsseStream $stream, int $pin, bool $output): void
    {
        $bit = 1 << ($pin + 4);
        $this->outputs = $output ? $this->outputs | $bit : $this->outputs & ~$bit;
        $stream->append($pin < 4 ? $this->lowByte() : $this->highByte());
    }

    /** Asks for the level of every pin: levelIn() reads one out of the answer. */
    public function levels(MpsseStream $stream): MpsseReply
    {
        return $stream->append(chr(GET_BITS_LOW).chr(GET_BITS_HIGH))->expect(2);
    }

    public static function levelIn(MpsseReply $levels, int $pin): bool
    {
        return (unpack('v', $levels->bytes)[1] >> ($pin + 4) & 1) === 1;
    }

    /** SPI: the chip select goes low, then the clock leaves its idle level if this mode works from the other one. */
    public function select(MpsseStream $stream, int $pin): void
    {
        $this->level($stream, $pin, false);

        if ($this->mode->clockWorksHigh() !== $this->mode->clockIdlesHigh()) {
            $this->driveClock($stream, $this->mode->clockWorksHigh());
        }
    }

    /** SPI: the chip select goes high before the clock goes back to idle, so the chip never sees that last edge. */
    public function deselect(MpsseStream $stream, int $pin): void
    {
        $this->level($stream, $pin, true);

        if ($this->mode->clockWorksHigh() !== $this->mode->clockIdlesHigh()) {
            $this->driveClock($stream, $this->mode->clockIdlesHigh());
        }
    }

    public function spiWrite(MpsseStream $stream, string $bytes): void
    {
        foreach (str_split($bytes, MpsseLimit::BLOCK->value) as $block) {
            $stream->append($this->transfer(MPSSE_DO_WRITE, strlen($block)).$block);
        }
    }

    public function spiWriteFrom(MpsseStream $stream, int $address, int $length): void
    {
        $this->spans($stream, MPSSE_DO_WRITE, $address, $length);
    }

    public function spiRead(MpsseStream $stream, int $length, int $into = 0): MpsseReply
    {
        foreach ($this->blocks($length) as $block) {
            $stream->append($this->transfer(MPSSE_DO_READ, $block));
        }

        return $stream->expect($length, $into);
    }

    public function spiExchange(MpsseStream $stream, string $bytes): MpsseReply
    {
        foreach (str_split($bytes, MpsseLimit::BLOCK->value) as $block) {
            $stream->append($this->transfer(MPSSE_DO_WRITE | MPSSE_DO_READ, strlen($block)).$block);
        }

        return $stream->expect(strlen($bytes));
    }

    public function spiExchangeInto(MpsseStream $stream, int $from, int $into, int $length): void
    {
        $this->spans($stream, MPSSE_DO_WRITE | MPSSE_DO_READ, $from, $length);
        $stream->expect($length, $into);
    }

    /** I2C: data falls while the clock is high. After a message it is a repeated START. */
    public function i2cStart(MpsseStream $stream): void
    {
        if (($this->levels & MpsseLine::CLOCK->value) === 0) {
            $this->hold($stream, clock: false, data: true);
        }

        $this->hold($stream, clock: true, data: true);
        $this->hold($stream, clock: true, data: false);
        $this->set(MpsseLine::CLOCK->value, false);                 // every byte starts and ends with the clock low
    }

    /** I2C: data rises while the clock is high. */
    public function i2cStop(MpsseStream $stream): void
    {
        $this->hold($stream, clock: false, data: false);
        $this->hold($stream, clock: true, data: false);
        $this->hold($stream, clock: true, data: true);
    }

    /** Each byte out, then its acknowledge bit in. */
    public function i2cWrite(MpsseStream $stream, string $bytes): MpsseReply
    {
        [$before, $after] = $this->i2cByteOut();
        $commands = '';

        foreach (str_split($bytes) as $byte) {
            $commands .= $before.$byte.$after;
        }

        return $stream->append($commands)->expect(strlen($bytes));
    }

    /** The same out of memory. The chip wants commands around each byte, so each one is a USB transfer of its own. */
    public function i2cWriteFrom(MpsseStream $stream, int $address, int $length): MpsseReply
    {
        [$before, $after] = $this->i2cByteOut();

        for ($i = 0; $i < $length; $i++) {
            $stream->append($before)->appendFrom($address + $i, 1)->append($after);
        }

        return $stream->expect($length);
    }

    /** Each byte in, then an acknowledge bit out: yes after every byte but the $last of the message. */
    public function i2cRead(MpsseStream $stream, int $length, int $into, bool $last): MpsseReply
    {
        $byte = $this->lowByte(released: true).$this->transfer(MPSSE_DO_READ, 1).$this->lowByte().chr($this->operation(MPSSE_DO_WRITE) | MPSSE_BITMODE)."\x00";
        $stream->append(str_repeat($byte."\x00", $length - 1).$byte.($last ? "\xFF" : "\x00"));

        return $stream->expect($length, $into);
    }

    /** @return array{string, string} the commands before a byte and after it, which is its acknowledge bit */
    private function i2cByteOut(): array
    {
        return [
            $this->lowByte().$this->transfer(MPSSE_DO_WRITE, 1),
            $this->lowByte(released: true).chr($this->operation(MPSSE_DO_READ) | MPSSE_BITMODE)."\x00",
        ];
    }

    /** Both I2C lines at these levels for half a clock period: a pin command takes the chip 0.2 µs, measured on an FT232H. */
    private function hold(MpsseStream $stream, bool $clock, bool $data): void
    {
        $this->set(MpsseLine::CLOCK->value, $clock);
        $this->set(MpsseLine::DATA_OUT->value, $data);
        $stream->append(str_repeat($this->lowByte(), (int) ceil(0.5 / $this->clockOf($this->divisor) / 0.2e-6)));
    }

    private function driveClock(MpsseStream $stream, bool $high): void
    {
        $this->set(MpsseLine::CLOCK->value, $high);
        $stream->append($this->lowByte());
    }

    private function set(int $bits, bool $high): void
    {
        $this->levels = $high ? $this->levels | $bits : $this->levels & ~$bits;
    }

    /** @param  bool  $released  data out let go, so the chip on the bus can drive the line */
    private function lowByte(bool $released = false): string
    {
        return chr(SET_BITS_LOW).chr($this->levels & 0xFF).chr($this->outputs & 0xFF & ($released ? ~MpsseLine::DATA_OUT->value : 0xFF));
    }

    private function highByte(): string
    {
        return chr(SET_BITS_HIGH).chr($this->levels >> 8).chr($this->outputs >> 8);
    }

    private function spans(MpsseStream $stream, int $ways, int $address, int $length): void
    {
        foreach ($this->blocks($length) as $block) {
            $stream->append($this->transfer($ways, $block))->appendFrom($address, $block);
            $address += $block;
        }
    }

    /** @return iterable<int> $length in command-sized blocks */
    private function blocks(int $length): iterable
    {
        for (; $length > 0; $length -= MpsseLimit::BLOCK->value) {
            yield min($length, MpsseLimit::BLOCK->value);
        }
    }

    private function transfer(int $ways, int $length): string
    {
        return chr($this->operation($ways)).pack('v', $length - 1);
    }

    /** Data goes out on one clock edge and is sampled on the other: which is which follows the level the clock works from. */
    private function operation(int $ways): int
    {
        $high = $this->mode->clockWorksHigh();

        return $ways
            | (($ways & MPSSE_DO_WRITE) !== 0 && ! $high ? MPSSE_WRITE_NEG : 0)
            | (($ways & MPSSE_DO_READ) !== 0 && $high ? MPSSE_READ_NEG : 0)
            | ($this->lsb_first ? MPSSE_LSB : 0);
    }

    /** Never faster than asked. I2C clocks three phases a bit instead of two. */
    private function divisorFor(int $hz): int
    {
        return min(0xFFFF, max(1, (int) ceil(60_000_000 / ($this->phases() * max($hz, 1)))) - 1);
    }

    private function clockOf(int $divisor): float
    {
        return 60_000_000 / ($this->phases() * ($divisor + 1));
    }

    private function phases(): int
    {
        return $this->mode === MpsseMode::I2C ? 3 : 2;
    }

    private function divisorCommand(): string
    {
        return chr(TCK_DIVISOR).pack('v', $this->divisor);
    }

    /** The engine from scratch, with the clock and every pin as recorded. */
    private function restart(): bool
    {
        $setup = (new MpsseStream)->append(
            chr(DIS_DIV_5).chr(DIS_ADAPTIVE)
            .chr($this->mode === MpsseMode::I2C ? EN_3_PHASE : DIS_3_PHASE)
            .chr($this->loopback ? LOOPBACK_START : LOOPBACK_END)
            .$this->divisorCommand().$this->lowByte().$this->highByte()
            .chr(GET_BITS_LOW).chr(SEND_IMMEDIATE),
        );
        $setup->expect(1);

        return $this->link->restart() && $this->carry($setup);
    }

    private function carry(MpsseStream $stream): bool
    {
        $hz = (int) $this->clockOf($this->divisor);

        if ($this->pumped()) {
            return $this->pump->exchange($stream, $hz);
        }

        $exchange = $this->link->submit($stream, $hz);

        while (! $exchange->done) {
            $this->link->poll($exchange, 1_000);
        }

        return $exchange->carried;
    }

    /** The main stack waits on USB itself; a fiber waits on the loop. */
    private function pumped(): bool
    {
        return ! is_null($this->pump) && ! is_null(Fiber::getCurrent());
    }
}
