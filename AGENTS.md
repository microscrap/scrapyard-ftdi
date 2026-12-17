# AGENTS.md — microscrap/scrapyard-ftdi

**Always read `.okf/index.md` first** before changing this package. Open only the concepts needed for the task; prefer `status: stable` when present. When you learn a durable package fact, update `.okf/` and append `.okf/log.md`.

## Role

The FTDI adapter for `scrapyard-io/framework` 0.11: the `ftdi` driver on the I2C, SPI, DigitalIO and UART managers, on `ext-ftdi` directly; no `microscrap/*` binding. Depends on the `gpio/*` splits, never on the whole framework.

## Rules

* `MpsseEngine` is the only class that writes MPSSE commands, and the only one that knows the pins' state. A stream is built and sent inside one `turn()`.
* Bytes PHP only moves are named by address and never enter PHP. `posi_mem_*` is for tests only.
* A stream that is lost has no transfer left in flight: the memory it named is the caller's again.
* libusb claims the device, so nothing here goes to a worker. Waits in a fiber go through the pump, never through a blocking call.
* The suite needs no board. A test that does skips itself until `SCRAPYARD_FTDI` names one.
* Prefer `is_null($var)` over a strict comparison with null.

## Quick OKF map

| Need | Concept |
|------|---------|
| Identity, provider, device naming, who holds a board | `.okf/overview.md` |
| The engine, streams, the link, the pump | `.okf/mpsse.md` |
| SPI, I2C and pins on it | `.okf/protocols.md` |
| Serial | `.okf/uart.md` |
| Scripted links, the real board, CI | `.okf/testing.md` |
