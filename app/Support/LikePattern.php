<?php

namespace App\Support;

final class LikePattern
{
    /**
     * Build a "contains" pattern for LIKE/ILIKE queries, escaping the wildcard
     * characters so user input is always matched literally.
     */
    public static function contains(string $term): string
    {
        return '%'.addcslashes($term, '\\%_').'%';
    }
}
