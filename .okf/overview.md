---
type: Concept
title: Overview
description: What scrapyard-ftdi ships, how it registers, how devices are named, and how one interface is kept to one engine.
tags: [overview, provider, stack]
status: draft
generated: { by: claude-opus-5-5/claude-code, at: "2026-12-15T05:14:31Z" }
sources:
  - id: scrapyardftdiserviceprovider
    resource: src/Providers/ScrapyardFTDIServiceProvider.php
    title: ScrapyardFTDIServiceProvider
  - id: ftdibridge
    resource: src/FtdiBridge.php
    title: FtdiBridge
  - id: mpssedevice
    resource: src/Mpsse/MpsseDevice.php
    title: MpsseDevice
---

# Stack position

```
ext-ftdi (libftdi, 1:1)
  → microscrap/scrapyard-ftdi            this package: the `ftdi` driver per protocol
    → scrapyard-io/framework (gpio/*)    managers, transports, transactions, loop and via()
```

Requires `gpio/{contracts,digital,i2c,spi,uart,nuts-and-bolts}` ^0.11.5 and `ext-ftdi` ^0.11.1, the first that takes addresses. Replaces `microscrap/scrapyard-usb` and `microscrap/mpsse`.

# Provider

`boot()` calls `extend('ftdi', …)` on each manager. The SPI and I2C drivers are given the `ftdi` DigitalIO driver of the same application: they register their engine there too, so the spare lines are pins with no `connectTo()`.

# Devices

- MPSSE: the `MpsseDevice` values. Only interfaces A and B of an FT2232H or FT4232H have an MPSSE engine.
- UART: a product name, or a USB product id. `path()` is `usb:<device>`.

# One engine per interface

`FtdiBridge` keeps, for the life of the process, which engine holds each interface. `ensureFree()` refuses before any USB traffic; the MPSSE claim is made in `MpsseDigitalIOConnectionDriver::register()`, which every MPSSE protocol goes through, and given back in its `disconnect()`. An interface DigitalIO opened for itself is refused to SPI and I2C.

The driver that opened an engine closes it. `MpsseDigitalIOConnectionDriver::closeConnection()` closes only one in `MpsseMode::PINS`.
