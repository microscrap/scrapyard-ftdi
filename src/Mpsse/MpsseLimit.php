<?php

namespace Microscrap\ScrapyardFTDI\Mpsse;

/** Sizes in bytes. */
enum MpsseLimit: int
{
    /** One libusb transfer: anything longer libftdi sends in turns, which would mix with the transfer queued after it. */
    case TRANSFER = 65_536;

    /** The data of one MPSSE command, so that a command with its data fits in one transfer. */
    case BLOCK = 64_512;
}
