<?php

namespace Microscrap\ScrapyardFTDI\Mpsse;

use Ftdi\FtdiProductId;

/** The FTDI interfaces that have an MPSSE engine. An FT4232H has one on channels A and B only. */
enum MpsseDevice: string
{
    case FT232H = 'ft232h';
    case FT2232H_A = 'ft2232hl-a';
    case FT2232H_B = 'ft2232hl-b';
    case FT4232H_A = 'ft4232hl-a';
    case FT4232H_B = 'ft4232hl-b';

    public function product(): FtdiProductId
    {
        return match ($this) {
            self::FT232H => FtdiProductId::FT232H,
            self::FT2232H_A, self::FT2232H_B => FtdiProductId::FT2232H,
            self::FT4232H_A, self::FT4232H_B => FtdiProductId::FT4232H,
        };
    }

    public function interface(): int
    {
        return match ($this) {
            self::FT232H, self::FT2232H_A, self::FT4232H_A => INTERFACE_A,
            self::FT2232H_B, self::FT4232H_B => INTERFACE_B,
        };
    }
}
