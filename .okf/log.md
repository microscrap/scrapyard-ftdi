# Directory update log

## 2026-12-15

* **Creation**: 0.11.5, replacing `microscrap/scrapyard-usb` with the MPSSE commands of `microscrap/mpsse` written here. New: transactions on SPI and I2C, sending from and receiving into memory, `speed()` on I2C, `loopback()`. Gone: `clockRate()`. The UART driver and the pump's turns are as they were in scrapyard-usb.
* **Tested**: Mac with an FT232H, PHP 8.4 NTS and ZTS: 77 passed, the loopback at 30 MHz included; by hand there, UART opens, sends and gives the board back to SPI. Pi 5 with no board, 8.4 ZTS and NTS: 66 passed, 11 skipped.
