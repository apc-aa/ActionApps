<?php

declare(strict_types=1);

namespace AA\Import;

/**
 * A source fed by a file the user uploads in the import of a slice, not by the network. The run
 * reads the file through Context::upload().
 */
interface Uploadable
{
    /** the accept attribute of the file field (".xml,text/xml") - a hint to the browser only;
     *  the source checks what the file holds */
    public static function accept(): string;
}
