<?php

namespace Microscrap\ScrapyardFTDI\Mpsse;

/** The engine's own lines, by their bit among D0-D7. */
enum MpsseLine: int
{
    /** D0 */
    case CLOCK = 0x01;

    /** D1 */
    case DATA_OUT = 0x02;

    /** D2 */
    case DATA_IN = 0x04;

    /** D3, the engine's own chip select: it stays high. */
    case PARKED = 0x08;
}
