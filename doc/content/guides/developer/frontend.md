---
title: Frontend assets
---

Biblioteca needs neither Node nor a bundler. [AssetMapper](https://symfony.com/doc/current/frontend/asset_mapper.html)
serves the files of `assets/` as they are, and the standalone [Tailwind](https://symfony.com/bundles/TailwindBundle/current/index.html)
binary builds the stylesheet.

## Working on the assets

Set `APP_ENV=dev` in your `.env.local`: in production, only compiled assets are served.

`composer install` downloads the JavaScript packages. Build the stylesheet once to get started:

```bash
docker compose exec biblioteca composer install
docker compose exec biblioteca bin/console tailwind:build
```

- **JavaScript** changes need no build: reload the page.
- **Styles** need a build after you change `assets/styles/`, use a Tailwind class for the first time, or pull changes that
  do. Leave the watcher running while you work on them:

  ```bash
  docker compose exec biblioteca bin/console tailwind:build --watch
  ```

Tailwind only looks for classes in the files listed by the `@source` lines of `assets/styles/ui.css`: add yours if it is
not covered.

{{< callout type="warning" >}}
If your changes do not show up, delete `public/assets/` and `var/assets/`. They are the compiled assets of production,
written by `asset-map:compile` (also run by `./upgrade.sh --with-assets`), and are served instead of your files.
{{< /callout >}}

## Writing JavaScript

- The browser loads the files directly, so relative imports need their extension: `import './search-state.js'`.
- Stimulus controllers go in `assets/controllers/` and are found automatically.
- A page with its own script needs an entry in `importmap.php`, loaded from its template. `importmap()` can be called only
  once per page, so list `ui` as well:

  ```twig
  {% block importmap %}{{ importmap(['ui', 'my-entry']) }}{% endblock %}
  ```

## Adding a package

```bash
docker compose exec biblioteca bin/console importmap:require <package>
```

This adds the package to `importmap.php`, which you commit, and downloads it to `assets/vendor/`, which you do not.

The ebook reader uses [foliate-js](https://github.com/johnfactotum/foliate-js), which its author does not publish on npm:
`assets/foliate-js/` is a copy of the files it needs. Its `README.md` explains how to update them.

## Production

The Docker image contains the compiled assets. To build them yourself:

```bash
docker compose exec biblioteca bin/console importmap:install
docker compose exec biblioteca bin/console tailwind:build --minify
docker compose exec biblioteca bin/console asset-map:compile
```
