---
title: Biblioteca
description: A self-hosted library for your ebooks and comics. Read in the browser or on your Kobo, find any book in a second, explore by genre, and keep your metadata tidy.
toc: false
layout: hextra-home
cascade:
  type: docs
---

<div class="hx:mt-6 hx:mb-6">
{{< hextra/hero-badge link="demo" >}}
  <span>Try the live demo</span>
  {{< icon name="arrow-circle-right" attributes="height=14" >}}
{{< /hextra/hero-badge >}}
</div>

<div class="hx:mt-6 hx:mb-6">
{{< hextra/hero-headline >}}
  Your ebook library,&nbsp;<br class="hx:sm:block hx:hidden" />beautifully organized
{{< /hextra/hero-headline >}}
</div>

<div class="hx:mb-12">
{{< hextra/hero-subtitle >}}
  Biblioteca is a self-hosted home for your ebooks and comics.&nbsp;<br class="hx:sm:block hx:hidden" />Read in the browser or on your Kobo, find any book in a second, explore by genre and keep your metadata tidy.
{{< /hextra/hero-subtitle >}}
</div>

<div class="hx:mb-16">
{{< hextra/hero-button text="Get started" link="installing/1-initial-setup" >}}
&nbsp;
{{< hextra/hero-button text="Take the tour" link="tour" style="background: transparent; color: inherit; border: 1px solid currentColor;" >}}
</div>

<img src="/biblioteca/images/screenshots/home.webp" alt="The home page of Biblioteca: reading statistics, activity over the year and the books you are reading" style="border-radius: 1rem; box-shadow: 0 25px 50px -12px rgba(0,0,0,.25); border: 1px solid rgba(127,127,127,.2);">

<div class="hx:mt-16"></div>

{{< hextra/feature-grid >}}
  {{< hextra/feature-card
    title="Find any book in a second"
    subtitle="Press Ctrl K anywhere: titles, authors, series, tags and summaries, typos forgiven. With an embedding model, search understands what you mean, not only the words."
    image="/images/screenshots/palette.webp"
    class="hx:aspect-auto hx:md:aspect-[1.1/1] hx:max-md:min-h-[340px]"
    imageClass="hx:top-[40%] hx:left-[24px] hx:w-[180%] hx:sm:w-[110%] hx:dark:opacity-80"
    link="guides/user/searching"
    style="background: radial-gradient(ellipse at 50% 80%,rgba(194,65,12,0.15),hsla(0,0%,100%,0));"
  >}}
  {{< hextra/feature-card
    title="Explore your shelves"
    subtitle="Series, authors and tags become places to wander: continue a series, start a new one, browse a genre tree, see what you read."
    image="/images/screenshots/series.webp"
    class="hx:aspect-auto hx:md:aspect-[1.1/1] hx:max-md:min-h-[340px]"
    imageClass="hx:top-[40%] hx:left-[24px] hx:w-[180%] hx:sm:w-[110%] hx:dark:opacity-80"
    link="guides/user/exploring"
    style="background: radial-gradient(ellipse at 50% 80%,rgba(13,148,136,0.15),hsla(0,0%,100%,0));"
  >}}
  {{< hextra/feature-card
    title="Read anywhere"
    subtitle="A reader in the browser for EPUB, comics and PDF, Kobo sync, OPDS for your reading apps, and sending books to your Kindle by email. Your progress follows you."
    image="/images/screenshots/reader.webp"
    class="hx:aspect-auto hx:md:aspect-[1.1/1] hx:max-md:min-h-[340px]"
    imageClass="hx:top-[40%] hx:left-[24px] hx:w-[180%] hx:sm:w-[110%] hx:dark:opacity-80"
    link="guides/user/reading"
    style="background: radial-gradient(ellipse at 50% 80%,rgba(79,70,229,0.15),hsla(0,0%,100%,0));"
  >}}
  {{< hextra/feature-card
    title="Tags that make sense"
    subtitle="Give tags a kind (genre, place, audience) and nest them: searching Fantasy finds Urban Fantasy too, and books that need better tags are flagged."
    icon="tag"
    link="guides/administrator/tags"
  >}}
  {{< hextra/feature-card
    title="Bring your own AI"
    subtitle="Connect Claude, ChatGPT or any MCP client: it writes summaries, tags your books and cleans up authors and series, with your approval."
    icon="chip"
    link="guides/administrator/mcp"
  >}}
  {{< hextra/feature-card
    title="A library for the whole family"
    subtitle="Each reader has their own progress, shelves and reading list. Limit children to the books for their age with audience tags."
    icon="user-group"
    link="guides/administrator/adding-users"
  >}}
  {{< hextra/feature-card
    title="Librarian tools"
    subtitle="Spot duplicate author spellings, missing volumes, books without summary or tags, files in the wrong place, and fix them in a few clicks."
    icon="adjustments"
    link="guides/administrator/library-cleanup"
  >}}
  {{< hextra/feature-card
    title="Yours, on your server"
    subtitle="Open source and self-hosted with Docker. Your books stay files in folders you choose; no account, no tracking."
    icon="server"
    link="installing/1-initial-setup"
  >}}
  {{< hextra/feature-card
    title="Looks good, day and night"
    subtitle="A clean interface that follows your system's dark mode, works on phones and tablets, and stays readable on e-ink screens."
    icon="moon"
    link="guides/user/update-settings"
  >}}
{{< /hextra/feature-grid >}}
