---
type: Concept
title: MPSSE engine
description: One class that writes MPSSE commands and knows the pins, streams of strings and addresses, libftdi asynchronous transfers behind a link, and turns on the event loop.
tags: [mpsse, ftdi, libusb, loop, memory]
status: draft
generated: { by: claude-opus-5-5/claude-code, at: "2026-12-15T05:14:31Z" }
sources:
  - id: mpsseengine
    resource: src/Mpsse/MpsseEngine.php
    title: MpsseEngine
  - id: mpssestream
    resource: src/Mpsse/MpsseStream.php
    title: MpsseStream
  - id: ftdilink
    resource: src/Mpsse/FtdiLink.php
    title: FtdiLink
  - id: mpssepump
    resource: src/Mpsse/MpssePump.php
    title: MpssePump
---

# Engine

`MpsseEngine` holds the level and direction of D0-D7 and C0-C7, and the divisor, as the commands recorded so far leave them. Its methods add commands to a stream; `send()` returns once the chip has run all of it. Recording changes the state at once, so a stream must be built and sent inside one `turn()`.

- Opening: interface, `ftdi_usb_open_desc_index`, latency 1 ms, 64 KiB chunks, no libusb timeouts; then `restart()`: bitmode reset, MPSSE, flush, and a set-up stream that asks for one answer. No answer means no engine.
- Clock: 60 MHz (÷5 off) over `2 × (divisor + 1)`, or `3 ×` with three-phase clocking for I2C. Never faster than asked.
- A stream with no reply gets a `GET_BITS_LOW`: its answer says everything before it ran. Every stream ends with `SEND_IMMEDIATE`.
- Data is written on one clock edge and sampled on the other, chosen by the level the clock works from. Modes 1 and 3 idle at the other level, so a selection begins and ends with one clock level command, chip select up first.

# Stream

`MpsseStream::$out` is a list of strings and `[address, length]` pairs, each at most 65,536 bytes; neighbouring strings join. One data command covers at most 64,512 bytes, so a header and its data fit a transfer. `expect()` adds a reply, for PHP or for an address. `reads()` groups replies: neighbours for PHP share a transfer, each address has its own.

# Link

`FtdiLink` carries one stream at a time with `ftdi_write_data_submit` and `ftdi_read_data_submit`.

- The first read is submitted before anything is written, so a stream that brings much in never stalls on a full chip.
- Writes queue sixteen deep. Reads go one at a time: libftdi receives them all through one buffer of the context.
- The deadline moves with every finished transfer: one second, plus twice the stream's time on the wire.
- A lost stream is cancelled transfer by transfer before `poll()` returns; then the engine restarts, with every pin as recorded.

# Pump

`MpssePump` exists once a driver dispatched a `via()` job (`rideOn()`). Turns are first in first out; `exclusive()` nested on the same stack runs at once. A fiber's exchange and pause wait on the loop, polled by a 1 ms timer that lives only while a turn is held or waiting. The main stack waits in `ftdi_handle_events_timeout`.

# Measured on an FT232H, PHP 8.4, macOS, 2026-12-15

| | |
|---|---|
| a pin command | 0.2 µs |
| 115,200 bytes from memory with a command and two pin moves, 30 MHz | 34.9 ms; the wire alone is 30.7 ms |
| pin, byte, pin, four bytes as four calls | 0.51 ms |
| the same as one transaction | 0.13 ms |
