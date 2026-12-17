---
type: Concept
title: SPI, I2C and pins
description: Each SPI call and transaction as one stream with chip select around it, I2C messages as a stream each so a NACK stops the group, and pins shared with both.
tags: [spi, i2c, digital, transactions]
status: draft
generated: { by: claude-opus-5-5/claude-code, at: "2026-12-15T05:14:31Z" }
sources:
  - id: mpssespitransport
    resource: src/SPI/MpsseSPITransport.php
    title: MpsseSPITransport
  - id: mpssespiconnectiondriver
    resource: src/SPI/MpsseSPIConnectionDriver.php
    title: MpsseSPIConnectionDriver
  - id: mpssei2ctransport
    resource: src/I2C/MpsseI2CTransport.php
    title: MpsseI2CTransport
  - id: mpssedigitalioconnectiondriver
    resource: src/Digital/MpsseDigitalIOConnectionDriver.php
    title: MpsseDigitalIOConnectionDriver
---

# SPI

- Registering sets every pin's level high while it is still an input, so a chip select comes up high when `getTransport()` claims it.
- A call is clock, chip select down, data, chip select up, in one stream. In `select()` chip select goes down with the first call and up at the end, and the engine's turn is held throughout.
- `transact()`: a pin on the same engine (`sharesEngine()`) is a command in the stream. A `wait()` or another driver's pin sends the stream first; chip select stays down across them. With another driver's pin it runs inside `select()`, because that write may hand the stack to another fiber.
- `failed_at` is the first segment of the lost stream. Chip select is raised afterwards, also when a pin throws.
- A closed pin is refused before anything is sent.

# I2C

- D1 is data out and D2 data in, joined on the board. Data out is let go (made an input) for an acknowledge and for bytes coming in. Three-phase clocking keeps data valid on both clock edges.
- START and STOP levels are repeated for half a clock period.
- The framework's `I2CMessages` cuts a transaction. Each message is one stream, and its acknowledge bits are read before the next: a NACK ends the group with a STOP, and nothing of the next message goes out.
- Every byte out needs pin commands around it, so each byte of a `writeFrom()` is a USB transfer of its own.
- A message is at most 8192 bytes, as on Linux.

# Pins

- 0-3 are D4-D7, 4-11 are C0-C7. Only D0, D1 and D3 are driven when an engine opens; the rest are inputs until `output()` or `input()` claims them, so a chip's output wired to one is never driven against.
- `write()` sets the pin and reads it back, and answers whether the line is at that level.
- An input is sampled: `pollEvery($ms)`, 10 by default.

# via()

A job runs in a loop fiber against the real transport; a named pool is refused. I2C has one queue per board.
