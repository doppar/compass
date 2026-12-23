<?php

namespace Doppar\Compass\Drivers\Tnt;

use Doppar\Compass\Search\Terms;
use TeamTNT\TNTSearch\Tokenizer\TokenizerInterface;

/**
 * Splits text like the other drivers do. TNTSearch's own tokenizer breaks
 * words at combining marks, which ruins scripts such as Bengali and Hindi.
 */
class WordTokenizer implements TokenizerInterface
{
    /**
     * @param mixed $text
     * @param array<string> $stopwords
     * @return array<string>
     */
    public function tokenize($text, $stopwords = [])
    {
        return is_scalar($text) ? array_diff(Terms::words((string) $text), $stopwords) : [];
    }

    /**
     * @return string
     */
    public function getPattern()
    {
        return '/[^\p{L}\p{N}\p{M}_]+/u';
    }
}
