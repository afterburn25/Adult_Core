<?php
declare(strict_types=1);

namespace AdultCore\Pro\Storage;

/** Internal exact byte-range reads. Storage never grants customer access. */
interface MediaObjectStore
{
    public function read(string $key,int $offset,int $length):string;
}
