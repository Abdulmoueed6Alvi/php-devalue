<?php

/*
 * Reads the data a SvelteKit page loads, the way the browser does, and
 * writes page data for a SvelteKit front end from PHP.
 *
 * SvelteKit serves a page's load data at <page>/__data.json; each node's
 * "data" is a devalue payload inside ordinary JSON. This runs on a saved
 * response, without a network call:
 *
 *     php examples/sveltekit-data.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Devalue\BigInt;
use Devalue\Devalue;
use Devalue\JsSet;

$response = '{"type":"data","nodes":[{"type":"data","data":[{"post":1},{"id":2,"title":3,"published":4,"tags":5},'
    . '["BigInt","1"],"Hi",["Date","2026-12-02T10:00:00.000Z"],["Set",6,7],"svelte","php"],"uses":{}}]}';

foreach (json_decode($response)->nodes as $node) {
    if ($node->type !== 'data') {
        continue;
    }
    $post = Devalue::unflatten($node->data)->post;
    printf(
        "%s %s %s %s\n",
        $post->title,
        $post->id,
        $post->published->format(DATE_ATOM),
        implode(', ', $post->tags->toArray())
    );
}

// And the other way: data for a SvelteKit front end from a PHP backend.
echo Devalue::stringify(['post' => ['id' => new BigInt(2), 'tags' => new JsSet(['new'])]]), "\n";
