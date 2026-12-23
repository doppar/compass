<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Search Driver
    |--------------------------------------------------------------------------
    |
    | Supported: "database", "meilisearch", "typesense", "elasticsearch",
    |            "algolia", "tnt", "memory", "null"
    |
    | "database" searches your own tables and needs no extra server. "memory"
    | is for tests, and "null" turns searching and indexing off.
    |
    */

    'driver' => env('COMPASS_DRIVER', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Index Prefix
    |--------------------------------------------------------------------------
    |
    | Added to every index name, so that several applications or environments
    | can share one search server.
    |
    */

    'prefix' => env('COMPASS_PREFIX', ''),

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | Update indexes in the background instead of during the request. Requires
    | the doppar/queue package. The "database" driver never needs it.
    |
    */

    'queue' => [
        'enabled' => env('COMPASS_QUEUE', false),
        'connection' => env('COMPASS_QUEUE_CONNECTION', null),
        'name' => env('COMPASS_QUEUE_NAME', 'default'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Drivers
    |--------------------------------------------------------------------------
    |
    | "settings" is merged into the index settings that Compass sends to the
    | search engine. "timeout" is in seconds.
    |
    */

    'drivers' => [

        'database' => [
            // PostgreSQL text search configuration. Migrations' fullText() uses "english".
            'language' => 'english',
            // SQLite FTS5 tokenizer.
            'tokenizer' => 'porter unicode61 remove_diacritics 2',
        ],

        'meilisearch' => [
            'host' => env('MEILISEARCH_HOST', 'http://127.0.0.1:7700'),
            'key' => env('MEILISEARCH_KEY', ''),
            'timeout' => 5,
            'settings' => [],
        ],

        'typesense' => [
            'host' => env('TYPESENSE_HOST', 'http://127.0.0.1:8108'),
            'key' => env('TYPESENSE_KEY', ''),
            'timeout' => 5,
            'settings' => [],
        ],

        'elasticsearch' => [
            'host' => env('ELASTICSEARCH_HOST', 'http://127.0.0.1:9200'),
            // Use an API key, or a username and password.
            'key' => env('ELASTICSEARCH_KEY', ''),
            'username' => env('ELASTICSEARCH_USERNAME', ''),
            'password' => env('ELASTICSEARCH_PASSWORD', ''),
            'analyzer' => 'standard',
            // Set to "AUTO" to tolerate typing mistakes.
            'fuzziness' => null,
            // Keep equal to the index's max_result_window.
            'window' => 10000,
            'timeout' => 5,
            'settings' => [],
        ],

        'algolia' => [
            'id' => env('ALGOLIA_APP_ID', ''),
            // The admin key, or a key that may search, add, delete and edit settings.
            'key' => env('ALGOLIA_SECRET', ''),
            // The number of results that can be paged through.
            'window' => 1000,
            'timeout' => 5,
            'settings' => [],
        ],

        'tnt' => [
            // Null stores the index files in storage/compass.
            'storage' => null,
            'stemmer' => \TeamTNT\TNTSearch\Stemmer\PorterStemmer::class,
        ],

    ],

];
