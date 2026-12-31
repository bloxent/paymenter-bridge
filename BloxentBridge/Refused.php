<?php

namespace Paymenter\Extensions\Servers\BloxentBridge;

use Exception;

/** The panel says no: it did not happen. The word is one of the panel's, the text is for the owner of the shop. */
class Refused extends Exception
{
    public function __construct(public readonly string $word, public readonly string $said = '')
    {
        parent::__construct($said ?: $word);
    }
}
