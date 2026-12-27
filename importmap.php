<?php

/**
 * Returns the importmap for this application.
 *
 * - "path" is a path inside the asset mapper system. Use the
 *     "debug:asset-map" command to see the full list of paths.
 *
 * - "entrypoint" (JavaScript only) set to true for any module that will
 *     be used as an "entrypoint" (and passed to the importmap() Twig function).
 *
 * The "importmap:require" command can be used to add new entries to this file.
 *
 * @return array<string, array{    // Import name as key, description of the imported file as value
 *     path: string,               // Logical, relative or absolute path to the file
 *     type?: 'js'|'css'|'json',   // Type of the file, defaults to 'js'
 *     entrypoint?: bool,          // Whether the file is an entrypoint, for 'js' only
 * }|array{
 *     version: string,            // Version of the remote package
 *     package_specifier?: string, // Remote "package-name/path" specifier, defaults to the import name
 *     type?: 'js'|'css'|'json',
 *     entrypoint?: bool,
 *     esm?: bool,                 // Whether jsDelivr's ESM build is used, defaults to true
 * }>
 */
return [
    'ui' => ['path' => './assets/ui.js', 'entrypoint' => true],
    'login' => ['path' => './assets/login.js', 'entrypoint' => true],
    'read-ebook' => ['path' => './assets/read-ebook.js', 'entrypoint' => true],
    '@hotwired/stimulus' => ['version' => '3.2.2'],
    '@orchidjs/sifter' => ['version' => '1.2.0'],
    '@orchidjs/unicode-variants' => ['version' => '1.2.2'],
    '@symfony/stimulus-bundle' => ['path' => './vendor/symfony/stimulus-bundle/assets/dist/loader.js'],
    '@symfony/ux-live-component' => ['path' => './vendor/symfony/ux-live-component/assets/dist/live_controller.js'],
    'blurhash' => ['version' => '2.0.5'],
    'shadcn/dist/tailwind.css' => ['version' => '4.24.1', 'type' => 'css'],
    'tom-select' => ['version' => '2.7.0'],
    'tom-select/dist/css/tom-select.bootstrap4.css' => ['version' => '2.7.0', 'type' => 'css'],
    'tom-select/dist/css/tom-select.bootstrap5.css' => ['version' => '2.7.0', 'type' => 'css'],
    'tom-select/dist/css/tom-select.default.css' => ['version' => '2.7.0', 'type' => 'css'],
    'tom-select/dist/css/tom-select.default.min.css' => ['version' => '2.7.0', 'type' => 'css'],
    'tw-animate-css/dist/tw-animate.css' => ['version' => '1.5.0', 'type' => 'css'],
    'vue' => ['version' => '3.5.48', 'package_specifier' => 'vue/dist/vue.esm-browser.prod.js', 'esm' => false],
    'vue-book-reader' => ['version' => '1.3.6', 'package_specifier' => 'vue-book-reader/dist/vue-book-reader.es.js', 'esm' => false],
];
