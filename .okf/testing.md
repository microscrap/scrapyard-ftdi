---
type: Concept
title: Testing
description: The suite reads recorded command streams from a scripted link, as a picture of the wires; the loopback tests run on a real board when one is named.
tags: [testing, pest, loopback, ci]
status: draft
generated: { by: claude-opus-5-5/claude-code, at: "2026-12-15T05:14:31Z" }
sources:
  - id: pest
    resource: tests/Pest.php
    title: Pest
  - id: scriptedmpsselink
    resource: tests/Fixtures/ScriptedMpsseLink.php
    title: ScriptedMpsseLink
  - id: loopbacktest
    resource: tests/SPI/LoopbackTest.php
    title: LoopbackTest
---

# Without a board

- `scriptedEngine()`: an `MpsseEngine` on `ScriptedMpsseLink`, which keeps each stream and answers it from `$replies` (`false`: the stream is lost).
- `wire($stream)` turns its commands into what happens on the wires: `D 11101z00`, `out 2c`, `in 3`. It throws on a command it does not know.
- `trace($stream)` in `I2C/ConversationTest` reads that as I2C (`S a6 ? 00 ?`), and throws when a byte is clocked with a line at the wrong level.
- `ScriptedSerialLink` plays a UART chip. `forgetBridges()` clears the process-wide claims.

# With a board

`SCRAPYARD_FTDI=ft232h`: `SPI/LoopbackTest`, the engine feeding its output back in. Nothing may be wired to C0 (its chip select) or C1 (a moved pin): both are driven. D4-D7 are not, being claimed by no slave or pin. Needs ext-posi for the memory.

I2C has had no chip on the wire yet: its streams are checked as recorded.

# CI

Ubuntu 24.04 and macOS 15, PHP 8.4, 8.5 and 8.6, NTS and ZTS: 12 jobs. Nothing is compiled. Ubuntu: PHP from packages.sury.org, or `php<series>-zts`, and `php<series>[-zts]-ftdi` from the php-io-extensions apt repository. macOS: `brew install php-io-extensions/tap/php<series>[-zts]-ftdi`, with Homebrew's `php@<series>` (or `php`) installed first for the NTS formula; the ZTS formula brings `shivammathur/php/php@<series>-zts`. Then `composer update` and `vendor/bin/pest --ci`, each run by that PHP.
