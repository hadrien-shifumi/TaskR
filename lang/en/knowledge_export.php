<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Knowledge base PDF export
    |--------------------------------------------------------------------------
    |
    | Labels of a project's PDF document. It is read outside the application,
    | sometimes on paper: every wording is explicit, and the footer is
    | assembled from two pieces — the current sheet number is computed by
    | the rendering engine, the total is known at the end.
    |
    */

    'document' => 'Knowledge base',
    'page_count' => 'Number of pages',
    'extracted_on' => 'Extracted on',
    'cover_pages' => ':count knowledge page exported',
    'cover_pages_plural' => ':count knowledge pages exported',
    'glossary' => 'Glossary',
    'contents' => 'Contents',
    'page' => 'Page',
    'page_of' => 'of :total',
    'image' => 'Image not included',
    'image_of' => 'Image not included: :subject',

];
