# microscrap/scrapyard-ftdi

[![Tests](https://github.com/microscrap/scrapyard-ftdi/actions/workflows/tests.yml/badge.svg)](https://github.com/microscrap/scrapyard-ftdi/actions/workflows/tests.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/microscrap/scrapyard-ftdi.svg)](https://packagist.org/packages/microscrap/scrapyard-ftdi)
[![License](https://img.shields.io/packagist/l/microscrap/scrapyard-ftdi.svg)](LICENSE)
[![Requires ext-ftdi](https://img.shields.io/badge/requires-ext--ftdi-777bb4?logo=php&logoColor=white)](https://github.com/php-io-extensions/ftdi)

The FTDI adapter for [`scrapyard-io/framework`](https://github.com/scrapyard-io/framework): the `ftdi` driver for I2C, SPI, digital pins and UART on a USB board such as the FT232H. It works on any Linux machine or Mac with a USB port.

```
ext-ftdi                             1:1 libftdi calls
  → microscrap/scrapyard-ftdi        the `ftdi` driver per protocol   ← this package
    → scrapyard-io/framework         managers, transports, transactions, the event loop and via()
```

| Protocol | Engine | Device names |
|---|---|---|
| I2C, SPI, digital | MPSSE | `ft232h`, `ft2232hl-a`, `ft2232hl-b`, `ft4232hl-a`, `ft4232hl-b` |
| UART | FTDI serial | product name (`ft232h`, `ft2232h`, `ft4232h`, `ft232r`, `ft230x`, …) or USB product id (`0x6014`) |

There is no PWM driver.

## Requirements

- PHP 8.4, 8.5 or 8.6, thread-safe or not, on Linux or macOS
- [`ext-ftdi`](https://github.com/php-io-extensions/ftdi) 0.12, one of these ways:
  - `php computer scrapyard:ext ftdi`, from `scrapyard-io/framework`, which asks which of the ways below to take
  - Debian 13, Ubuntu 24.04 or 26.04: `apt install php8.4-ftdi`, or `php8.4-zts-ftdi`, from the [php-io-extensions apt repository](https://github.com/php-io-extensions/apt)
  - macOS: `brew install php-io-extensions/tap/php8.4-ftdi`, or `php8.4-zts-ftdi`, from the [php-io-extensions Homebrew tap](https://github.com/php-io-extensions/homebrew-tap)
  - Any PHP, built on the machine: `pie install php-io-extensions/ftdi`, after libftdi1 and libusb-1.0 (`apt install libftdi1-dev libusb-1.0-0-dev pkg-config`, or `brew install libftdi`)
- `scrapyard-io/framework` 0.12, or just the `gpio/*` components it is split into
- On Linux, access to the USB device. For example, add `/etc/udev/rules.d/99-ftdi.rules`:

  ```
  SUBSYSTEM=="usb", ATTR{idVendor}=="0403", MODE="0660", GROUP="plugdev"
  ```

  Then reload udev and add your user to `plugdev`. When libftdi opens an interface it detaches the kernel's `ftdi_sio` driver, so the board's `/dev/ttyUSB` node disappears while this adapter holds it.

## Installation

```bash
composer require microscrap/scrapyard-ftdi
```

The service provider is discovered automatically and registers `ftdi` on the DigitalIO, I2C, SPI and UART managers. Make it the default in `config/gpio.php`, or name it at each call.

### Coming from `microscrap/scrapyard-usb`

- The driver is named `ftdi`, so `'driver' => 'usb'` in a circuit's config becomes `'driver' => 'ftdi'`.
- `speed($hz)` sets the clock on I2C as it does on SPI. `clockRate()` and `MPSSEClockRate` are gone.
- `microscrap/mpsse` is not used any more.

## Usage

An FT232H runs one of these at a time, so each example below is a separate board, or the same board after `disconnect()`.

SPI, with chip select on D4 (`0`) and a data/command pin on D5 (`1`):

```php
use GeneralPurposeIO\Contracts\NutsAndBolts\Transaction;
use GeneralPurposeIO\NutsAndBolts\TransactionRunner;

$panel = app('gpio.spi')->driver('ftdi')->connectTo('ft232h')->speed(30_000_000)->register()->device('ft232h', 0);
$dc = app('gpio.digital')->driver('ftdi')->output('ft232h', 1);

TransactionRunner::run($panel, (new Transaction)
    ->line($dc, false)->write("\x2C")
    ->line($dc, true)->writeFrom($address, $length));
```

I2C:

```php
$sensor = app('gpio.i2c')->driver('ftdi')->connectTo('ft232h')->register()->device('ft232h', 0x76);
$id = $sensor->writeRead([0xD0], 1);
```

Serial, on the chip's UART engine:

```php
$radio = app('gpio.uart')->driver('ftdi')->connectTo('ft232h')->baud(115_200)->register()->device('ft232h');
$radio->write("AT+VER?\r\n");
$reply = $radio->readUntil("\r\n", timeout_ms: 1000);
```

The framework's README covers the transports, the event loop and `via()`. What this adapter adds:

### Transactions

- **SPI**: the whole transaction is one command stream, with pins of the same board moved inside it. A pause, or a pin another driver holds, ends the stream; the chip has run all of it by then.
- **I2C**: each message is a stream of its own, because the next may only start once the chip has acknowledged the one before. `read()` and `readInto()` can share a message.
- **Memory**: `writeFrom()`, `readInto()` and `exchangeInto()` hand the address to libusb. PHP never holds the bytes.
- A refusal names the first segment of the stream that was lost, or of the I2C group the chip did not acknowledge.
- A 240×240 16-bit frame takes 34.9 ms from memory to an FT232H at 30 MHz, of which the wire alone takes 30.7 ms.

### One engine per interface

An FTDI interface runs its MPSSE engine or its UART engine, never both. Once one is registered, opening the other on the same interface throws before any USB traffic. `disconnect()` frees the interface for the other engine.

A UART on an FT2232H or FT4232H uses interface A, the same interface as `ft2232hl-a` / `ft4232hl-a`.

I2C and SPI share their engine with the `ftdi` digital driver, so the spare lines are pins at once with no `connectTo()`. Connect I2C or SPI first: both refuse an interface the digital driver opened on its own.

### Digital pins

- Pins 0-3 are D4-D7, and 4-11 are C0-C7.
- Every pin is an output at low level from the moment the engine opens, until `input()` turns it round. On an SPI bus they start high.
- FTDI pins have no interrupt, so edges are level changes between samples.
- A watched input is sampled on a loop timer every 10 ms; set another interval with `pollEvery($ms)`. Blocking `listen()` samples at the same interval.

### I2C

- D0 is the clock. D1 and D2 are joined: they are data out and data in. Fit pull-ups on both bus lines.
- The default clock is 400 kHz; set another with `connectTo('ft232h')->speed(100_000)`.
- Framing matches Linux `I2C_RDWR`: `writeRead()` uses a repeated START, and `bulkWrite()` puts each chunk behind its own START with one STOP at the end.

### SPI

- D0 is the clock, D1 data out and D2 data in.
- Chip selects are pins: 0-3 are D4-D7, and 4-11 are C0-C7. D3, the engine's own chip select, stays high.
- A pin used as a chip select is an output from then on.
- All four modes work. The clock is the fastest the chip has that is not above what you asked for, up to 30 MHz.
- `speed($hz)` on a slave gives it its own clock, and the engine switches clocks between slaves as needed.
- `connectTo('ft232h')->loopback()` feeds data out back into data in inside the chip, for trying a board with nothing wired to it.

### UART

- Reads are sized to 10 ms of line data, so a device that streams constantly cannot hold a caller or the loop.
- Sends are asynchronous USB transfers, and a send that wrote less than it was given throws.
- A device unplugged mid-read throws instead of returning silence.
- A watched port is sampled every 10 ms, because USB completions cannot wake the event loop.
- `dtr()` and `rts()` drive the modem lines. Both are released when the port opens.
- `close()` waits up to a second for a running send to finish.

### Offloading

libusb holds the device for this process, so `via()` jobs cannot move to a worker:
- A job runs in a loop fiber against the real device, and the loop turns while its USB traffic is under way.
- It takes turns with everything else on the interface.
- `via()` accepts no target name.

## Testing

```bash
composer install
vendor/bin/pest
```

The suite reads the command streams handed to a scripted link, so it runs without a board. `SCRAPYARD_FTDI=ft232h vendor/bin/pest` also runs the loopback tests on a real one. They need ext-posi, and nothing wired to C0 or C1.

## License

MIT. See [LICENSE](LICENSE).
