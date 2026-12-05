<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Export PDF de la base de connaissance
    |--------------------------------------------------------------------------
    |
    | Libellés du document PDF d'un projet. Il est lu hors de l'application,
    | parfois sur papier : chaque mention est explicite, et le pied de page
    | est assemblé de deux morceaux — le numéro de feuille courant est
    | calculé par le moteur de rendu, le total est connu à la fin.
    |
    */

    'document' => 'Base de connaissance',
    'page_count' => 'Nombre de pages',
    'extracted_on' => 'Extraite le',
    'cover_pages' => ':count page de connaissance exportée',
    'cover_pages_plural' => ':count pages de connaissance exportées',
    'glossary' => 'Lexique',
    'contents' => 'Sommaire',
    'page' => 'Page',
    'page_of' => 'sur :total',
    'image' => 'Image non reprise',
    'image_of' => 'Image non reprise : :subject',

];
