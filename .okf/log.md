# Directory update log

## 2026-12-19

* **Version**: 0.12.0 with the Venusian 0.12 ecosystem: `version` 0.12.0, `dev-main` → `0.12.x-dev`, `ext-ftdi` `^0.12.0`, `gpio/*` and `venusian-voyager/*` `^0.12.0`, Pest v5. CI installs ext-ftdi at ^0.12 and runs PHP 8.4, 8.5 and 8.6. No API change.

## 2026-12-15

* **Creation**: 0.11.5, replacing `microscrap/scrapyard-usb` with the MPSSE commands of `microscrap/mpsse` written here. New: transactions on SPI and I2C, sending from and receiving into memory, `speed()` on I2C, `loopback()`. Gone: `clockRate()`. The UART driver and the pump's turns are as they were in scrapyard-usb.
* **Tested**: Mac with an FT232H, PHP 8.4 NTS and ZTS: 77 passed, the loopback at 30 MHz included; by hand there, UART opens, sends and gives the board back to SPI. Pi 5 with no board, 8.4 ZTS and NTS: 66 passed, 11 skipped.
