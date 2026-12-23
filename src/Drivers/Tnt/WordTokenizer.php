<?php

namespace Doppar\Compass\Drivers\Tnt;

use Doppar\Compass\Search\Terms;
use TeamTNT\TNTSearch\Tokenizer\TokenizerInterface;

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
