<?php

declare(strict_types=1);

namespace AA\Credential;

/** Where a key for an outside service is set; the most specific one that has the service wins. */
enum Level: string
{
    case Field   = 'field';     // one field of a slice
    case Module  = 'module';
    case Site    = 'site';      // the Site module of the website the module belongs to
    case Install = 'install';   // config.php
}
