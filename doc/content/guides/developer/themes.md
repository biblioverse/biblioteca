---
title: Themes
---

Biblioteca has a light and a dark theme. In their profile, users choose **Default**, which follows their system, or
**Dark**.

## Changing the colors

The colors are CSS variables in `assets/styles/ui.css`: `:root` holds the light theme and `.dark` the dark one. For
example, `--primary` is the color of the main buttons and links.

Rebuild the stylesheet after a change (see [Frontend assets](../frontend/)):

```bash
docker compose exec biblioteca bin/console tailwind:build
```

## Creating a new theme

{{% steps %}}

### Add your theme to the profile form

In `src/Form/ProfileType.php`:

```php
->add('theme', ChoiceType::class, [
    'choices' => [
        'profile.form.theme.default' => 'default',
        'profile.form.theme.dark' => 'dark',
        'profile.form.theme.cool' => 'cool',
    ],
])
```

Add the `profile.form.theme.cool` label to the `messages+intl-icu.*.yaml` files in `translations/`.

### Set its class on the page

In `templates/ui/bare.html.twig`, which every page uses, put the name of the theme on the `<html>` tag:

```twig
<html lang="{{ app.locale }}" class="{{ theme in ['dark', 'cool'] ? theme }}">
```

A few lines below, exclude it from the script that follows the system's theme:

```twig
{% if theme not in ['dark', 'cool'] %}
```

### Define its colors

In `assets/styles/ui.css`, add a block after `.dark`. The variables you leave out keep their light theme value:

```css
.cool {
    --background: oklch(0.98 0.01 230);
    --primary: oklch(0.55 0.15 240);
}
```

### Test the theme

Rebuild the stylesheet, then choose your theme in your profile.

{{% /steps %}}
