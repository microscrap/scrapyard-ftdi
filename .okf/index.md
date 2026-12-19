---
okf_version: "0.2"
---

# microscrap/scrapyard-ftdi — knowledge bundle

FTDI adapter for `scrapyard-io/framework` 0.12. Registers the `ftdi` driver on the I2C, SPI, DigitalIO and UART managers, on `ext-ftdi` directly.

Read this index first, then only the concepts the task needs. Every concept is `status: draft` until a human verifies it.

# Concepts

* [overview.md](/overview.md) - stack position, provider, device naming, one engine per interface
* [mpsse.md](/mpsse.md) - the engine, its streams, libftdi's asynchronous transfers, the pump
* [protocols.md](/protocols.md) - SPI, I2C and digital pins on the engine, transactions
* [uart.md](/uart.md) - the serial engine through a SerialLink
* [testing.md](/testing.md) - scripted links, the wire() picture, the loopback on a real board, CI

# Log

* [log.md](/log.md)
