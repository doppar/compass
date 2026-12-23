<?php

namespace Doppar\Compass\Search;

final class Terms
{
    /**
     * Split text into lowercase words, keeping combining marks with their letters.
     *
     * @param string $text
     * @return list<string>
     */
    public static function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\p{M}_]*/u', mb_strtolower($text), $matches);

        return $matches[0];
    }
}
