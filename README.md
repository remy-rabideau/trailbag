# 🏔️ TrailBag — Backpacking Recipe Planner

> **Made with Claude** · A single-file web app for planning and optimizing backpacking meals.

TrailBag helps you build dehydrated/freeze-dried meal recipes, track nutritional data, calculate water requirements, and rank recipes by caloric density — everything you need to pack smart and eat well on trail.

---

## Features

- **Recipe Builder** — Create multi-ingredient meal recipes with per-gram nutritional data
- **Serving Scaler** — Scale any recipe up or down and watch all weights, water, and macros update live
- **Water Calculator** — Automatically computes rehydration water needed per ingredient based on rehydration ratios
- **Caloric Density Rankings** — Ranks all your recipes by calories per ounce of dry weight so you know what earns its pack space
- **Nutrition Breakdown** — Tracks calories, fat, sodium, carbs, fiber, and protein per recipe
- **Custom Order** — Drag recipes, ingredients, and the ingredients inside a recipe by their ⠿ handle (or focus the handle and use the arrow keys) to put them in any order; the order is saved and kept in exports
- **Ingredient Folders** — Group ingredients into folders you can collapse, rename and reorder within
- **Printable Recipe Cards** — Generates a clean, print-ready card for each recipe with an ingredient table and nutrition summary
- **Import / Export** — Back up and restore your entire ingredient and recipe database as JSON
- **Accounts** — Optional username/password sign-in that saves your recipes on the server (needs PHP hosting)
- **Multiple Tabs & Devices** — Open tabs stay in sync, and changes made in two places are merged instead of overwriting each other (if both change the same value, the last save wins)
- **Persistent Storage** — Without an account, data is saved to `localStorage`; your recipes survive page refreshes

---

## Layout

The folder mirrors the live site, **trailbag.camp**:

```
index.html        home page                    trailbag.camp
about.html        about + how to use it        trailbag.camp/about
starter-ingredients.html                 trailbag.camp/starter-ingredients
                  download page for the file below
trailbag-starter-ingredients.json        ingredients to import into the app
site.css          styles for the three pages above
.htaccess         /about and /starter-ingredients URLs, redirects, blocks database files
app/              the app itself               app.trailbag.camp
  index.html      the whole app (React via CDN, no build step)
  api.php         accounts + saving (PHP + SQLite)
  .htaccess       clean URLs (/recipes/abc), blocks database files
  data/.htaccess  blocks web access to the database folder
```

The app uses real page URLs (`/recipes`, `/recipes/<id>`, `/ingredients`, `/rankings`); `app/.htaccess` sends them all to `app/index.html`. Old `#/recipes` links still work and are rewritten to the new form. Opened straight from disk (`app/index.html`), the app falls back to `#/` URLs and keeps data in the browser.

---

## Accounts (optional)

When TrailBag is hosted on a server with PHP, people can create an account with a username and password. Their recipes are then saved on the server and follow them to any device. Without an account (or when the file is opened locally), everything works as before and data stays in the browser.

### Deploying (DirectAdmin / shared hosting such as WebHostingPad)

1. Upload the root files (`index.html`, `about.html`, `starter-ingredients.html`, `trailbag-starter-ingredients.json`, `site.css`, `.htaccess`) to `domains/trailbag.camp/public_html/`.
2. Create the subdomain **app.trailbag.camp**; its folder is `public_html/app/`. Upload everything in `app/` there, including `app/data/.htaccess`.
3. The SQLite database (`app/data/trailbag.sqlite`) is created on the first request. Requirements: PHP 7.4+ with the `pdo_sqlite` extension (on by default on most hosts; see **PHP Version Selector → Extensions**).

When updating, upload `app/index.html` and `app/api.php` together, then reload any TrailBag tabs that were already open. Never overwrite `app/data/trailbag.sqlite` on the server; it holds everyone's recipes.

The app also works in any other folder or domain: it works out its own base path, so the `trailbag.camp`-specific parts are only the redirect in `app/.htaccess` and the About link (`ABOUT_URL` in `app/index.html`).

**Check it's locked down:** visiting `https://app.trailbag.camp/data/trailbag.sqlite` should give a *403 Forbidden*. For extra safety you can move the database outside `public_html` by editing `DB_PATH` at the top of `api.php`.

**Settings** (top of `api.php`):
- `ALLOW_REGISTRATION` — set to `false` to stop new sign-ups once your own accounts exist.
- `SESSION_DAYS` — how long someone stays signed in without visiting (default 30).

Passwords are stored as bcrypt hashes, repeated failed logins from one IP are throttled, and the session cookie is `HttpOnly`/`SameSite=Lax` (and `Secure` over HTTPS). Use HTTPS so passwords aren't sent in the clear.

When someone creates an account in a browser that already has recipes saved locally, those recipes are copied into the new account.

To reset a forgotten password there's no email flow; delete the user's row with a SQLite tool (or ask Claude to add an admin reset script).

---

## How It Works

### Ingredients

Each ingredient stores per-gram nutritional values and a **rehydration ratio** (how many grams of water the ingredient absorbs when rehydrated). A ratio of `2.0` means 100g dry weight requires 200g of water. Use `0` for foods that need no water.

Built-in defaults include instant rice, freeze-dried chicken, dehydrated black beans, and tomato powder. You can add, edit, or delete any ingredient.

An ingredient can be in one folder, saved as a `folder` name on the ingredient itself. A folder exists as long as something is in it, so one that becomes empty disappears. Removing a folder keeps its ingredients.

### Recipes

A recipe is a named collection of ingredients with dry weights in grams. TrailBag computes totals for:

- Dry pack weight (g and oz)
- Water needed for rehydration (g and oz)
- Total calories
- Full macronutrient breakdown

Recipes support a **base servings** count. You can view any recipe scaled to a different number of servings without modifying the base.

### Rankings

The Rankings tab sorts all recipes by **cal/oz** (calories per ounce of dry weight) — the standard backpacker efficiency metric. Top three get 🥇🥈🥉.

---

## Data Format

Import/export uses a simple JSON structure:

```json
{
  "ingredients": [
    {
      "id": "abc123",
      "name": "Instant Rice",
      "folder": "Grains",
      "rehydrationRatio": 1.5,
      "calPerG": 3.6,
      "fatPerG": 0.005,
      "sodiumPerG": 0.002,
      "carbPerG": 0.79,
      "fiberPerG": 0.01,
      "proteinPerG": 0.07
    }
  ],
  "recipes": [
    {
      "id": "def456",
      "name": "Rice & Chicken Bowl",
      "servings": 1,
      "items": [
        { "ingredientId": "abc123", "grams": 80 }
      ]
    }
  ]
}
```

`folder` is optional.

---

## Tech Stack

- **React 18** (via CDN, no bundler)
- **Babel Standalone** for in-browser JSX transpilation
- **localStorage** for persistence, plus an optional **PHP + SQLite** backend (`api.php`) for accounts
- Zero external UI libraries — all styling is inline React

---

## License

MIT
