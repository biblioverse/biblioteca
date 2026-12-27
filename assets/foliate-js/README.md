# foliate-js

Renders the EPUB and MOBI files in the browser, for `assets/controllers/ebook_reader_controller.js`.

- Source: <https://github.com/johnfactotum/foliate-js>, commit `78914aef4466eb960965702401634c2cb348e9b1` (2026-05-01).
- License: MIT (`LICENSE`). `vendor/zip.js` is [zip.js](https://github.com/gildas-lormeau/zip.js) (BSD-3-Clause) and
  `vendor/fflate.js` is [fflate](https://github.com/101arrowz/fflate) (MIT), as shipped by foliate-js.

It is copied here because its author does not publish it on npm: the `foliate-js` package there is someone else's
modified copy.

Only the files needed for EPUB and MOBI are here, unchanged except `view.js`. What would import the missing files is
removed from it: the other formats (PDF, CBZ, FB2, directories) in `makeBook()`, `search()` and `initTTS()`.

Books may contain scripts, and foliate-js cannot sandbox them: the page needs a Content-Security-Policy that blocks them
(set in `BookController::read()`). Do not use these files on a page without it.

To update, copy the same files from a newer commit, remove the same parts of `view.js` and change the commit above.
