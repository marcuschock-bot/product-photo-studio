# Agent guidance for this Drupal site

This codebase is a Composer-managed Drupal site.

## Detect the command runner first

Do not assume DDEV is installed. Before running anything, work out how this codebase invokes Composer
and Drush, from the project root:

1. **DDEV (preferred)** — a `.ddev/` directory exists *and* `ddev` is on `PATH` (`command -v ddev`).
   Use `ddev composer` and `ddev drush`, as described below.
2. **Local PHP + Composer** — no usable `ddev`, but `composer` is on `PATH` (`command -v composer`).
   Run `composer install` if `vendor/` doesn't exist yet. Use plain `composer`, and check
   whether `vendor/bin/drush` exists (some packages of this project ship without Drush), if it does, use that (not a global `drush`); if it doesn't, skip the Drush workflow below.

State which one you picked before running commands. If neither applies, stop and report it rather
than guessing at a command that will fail. In the workflow sections below, substitute the Composer
and Drush commands for the option you resolved.

## Local environment (DDEV)

Run commands from the project root:

- Start or restart the local environment with `ddev start`, `ddev restart`, and `ddev stop`.
- Install PHP dependencies with `ddev composer install`.
- Open the site with `ddev launch`.
- Run Drush commands with `ddev drush <command>` such as `status`, `user:login`,  `cache:rebuild`, and `updatedb`.

DDEV project config lives in `.ddev/config.yaml`. Use `.ddev/config.local.yaml` for machine-specific overrides.

## Common Drupal workflows

- Add a module with `ddev composer require drupal/<project>`, then  `ddev drush pm:enable --yes <module_machine_name>`, then `ddev drush cache:rebuild`.
- Apply database updates after code changes with `ddev drush updatedb --yes`.
- Import repository configuration into the site with `ddev drush config:import --yes`.
- Export site configuration back to the repo with `ddev drush config:export --yes`.

## Guardrails

- Do not commit secrets or machine-local overrides such as `.env`, `settings.local.php`, or `.ddev/config.local.yaml`.
- Do not commit `vendor/` or uploaded files under `web/sites/*/files`.
- Do not edit Drupal core or contributed projects in place.
- Put custom code in `web/modules/custom` and `web/themes/custom`.

## References

- https://docs.ddev.com/en/stable/
- https://www.drupal.org/docs/administering-a-drupal-site/configuration-management/workflow-using-drush

## Product Photo Studio (hackathon project)

### Day 1 verified setup

- Project root: `/home/marcuschock/Projects/drupal-cms`
- Drupal docroot: `web`
- DDEV project: `drupal-cms`, type `drupal11`, PHP 8.4, MariaDB 11.8
- Local URL: `https://drupal-cms.ddev.site`
- Custom module path: `web/modules/custom/product_photo_studio`
- Module machine name: `product_photo_studio`
- Controller route: `/product-studio`
- Permission used: `access administration pages`

The module has four files: `product_photo_studio.info.yml`, `product_photo_studio.routing.yml`, `product_photo_studio.module`, and `src/Controller/ProductPhotoStudioController.php`. The route is registered and returns a render array with `<h1>Product Photo Studio</h1><p>The module is working.</p>`.

Docker is currently unreachable from this workspace (`permission denied ... /var/run/docker.sock`, and `sudo` is unavailable inside this container), so `ddev start`, `ddev drush en product_photo_studio -y`, `ddev drush cr`, and the live page check are still pending. Run them from a shell with Docker access once available:

    ddev start
    ddev drush en product_photo_studio -y
    ddev drush cr

Then open <https://drupal-cms.ddev.site/product-studio> while logged in as an admin; it should show "Product Photo Studio" and "The module is working."

There is no Git repository at the project root (`git status` reports `fatal: not a git repository`), so there is no existing work to preserve in version control and nothing to commit yet.

### Image provider status

No image-generation provider or API credentials have been identified in the repo. No provider test has been run and no generated image exists yet. Next agent: ask the user for (1) the provider name they have access to and (2) the path to one sample product photo, then use that provider's documented image-to-image endpoint. Read the API key from an environment variable, keep test inputs/outputs outside Git, and save the generated file locally before marking the test as passed.

### Day 2 goal

Connect one mobile photo upload and a preset selector to the verified provider. Upload form -> provider call -> save result to the Media Library.

## Day 2+ state (2026-12-01)

Provider decisions, based on the ILMUcode `knowledge.md`:

- **ILMU API** (`ILMU_API_KEY`, base `https://api.ilmu.ai/v1`) supports chat, vision, and audio **but not image generation**. Use it for the AI product description via `/chat/completions` with a vision model such as `gpt-4.1-mini`.
- **Image generation**: use an OpenAI-compatible image-edit provider. Pollinations `https://image.pollinations.ai/openai` exposes `/v1/images/edits` and accepts a reference image; it needs a separate free key from https://enter.pollinations.ai/keys. Any other OpenAI-compatible endpoint works too because base URL, model, and key-env name are all configurable at `/admin/config/media/product-photo-studio`.
- Keys are always read from environment variables named in settings (never stored in config/db).
- This sandbox has no network and no Docker access, so the live provider test is still pending.

Module now includes:

- `/product-studio` — landing page (permission: `access content`)
- `/product-studio/generate` — multi-file upload, preset selector, provider call, Media Library save (permission: `access content`)
- `/admin/config/media/product-photo-studio` — provider settings (permission: `administer site configuration`)
- Presets: Neutral studio, Dark premium, Lifestyle, Pure white
- One reference image per output; a later slice can generate additional angles per uploaded photo.
- Env vars expected by default: `POLLINATIONS_API_KEY`, `ILMU_API_KEY`. Set them in `.ddev/config.local.yaml` under `web_environment:`, then `ddev restart`.
- Uploads go to the `temporary://product-photo-studio` directory, outputs to `public://product-photo-studio`, saved as `image` media.

### Manual provider test (run from a terminal with internet)

    bash /tmp/test_provider.sh /path/to/product.jpg

Requires `POLLINATIONS_API_KEY` in the environment. Saves the generated image to `~/product-photo-studio-test-*.png` and prints its MIME type so it can be verified as a real image. Replace `gptimage` with another model name if the provider rejects it.

### DDEV/PHP env var fix (2026-12-01)

`web_environment` values in `.ddev/config.local.yaml` are injected into the web container but are not always visible to PHP-FPM, so `getenv()` in Drupal returned false even after `ddev restart`. The module now uses `Drupal\product_photo_studio\EnvKey::get()`, which falls back to reading `/proc/1/environ` for the container-level variable. After changing keys: `ddev restart` then `ddev drush cr`.

### GenerateForm DI fix (2026-12-01)

The submitted form was rebuilt from cache without constructor injection, so the typed `entityTypeManager` property was uninitialized. The form now only injects `ImageProvider` and resolves the file storage lazily via `\Drupal::service('entity_type.manager')` inside `submitForm()`. After code changes: `ddev drush cr`.

### GenerateForm rebuilt without constructor DI (2026-12-01, second fix)

Drupal rebuilds submitted forms from cache without running constructors, so every constructor-injected property (first `entityTypeManager`, then `provider`) was uninitialized on submit. The form now has no constructor at all: both the provider and entity storage are fetched lazily via `\Drupal::service(...)` at call time. This is the reliable pattern for Drupal 11 FormBase classes.

### Pollinations endpoint fix (2026-12-01)

The first generation ignored the reference image because it was sent to the legacy `https://image.pollinations.ai/openai` path, which behaves like text-to-image (`/image` model). Fixed by:

- Default base URL is now `https://gen.pollinations.ai/v1` (the OpenAI-compatible edits API).
- The service normalizes any legacy base URL to `/v1/images/edits`.
- The upload part now declares `Content-Type: image/jpeg` so the provider parses the multipart file as an image.
- Prompts lead with "Using the supplied reference image of a real product…" to force reference-first generation.

The saved settings in the database may still hold the old URL: visit `/admin/config/media/product-photo-studio` and set Image API base URL to `https://gen.pollinations.ai/v1` (or just save the form after `ddev drush cr`).

### Model fix (2026-12-01): Pollinations 402

`gptimage` uses the paid balance only. The free-tier edit-capable model is **FLUX.2 Klein 4B** (model id `klein`) — accepts a reference image and runs on the free/Quest balance. The settings form is now a dropdown defaulting to `klein`, with paid options (nanobanana, seedream, gptimage) listed for later comparison.

### Furniture + review slice (2026-12-01)

The project is furniture-focused (cabinets, mattresses, sofas). Changes:

- Upload form collects admin measurements (length/width/height cm, weight kg, material) in a `product_details` fieldset.
- `describe()` now passes those measurements to the ILMU vision model with an explicit "use ONLY these, do not invent" instruction.
- Generated media are saved **unpublished (drafts)**, WordPress-style.
- New route `/admin/content/product-studio/reviews` shows a review queue: preview, editable title/description, publish checkbox. Approving sets the media to published.
- Generate form redirects to the review queue instead of the Media Library.
- Studio CSS added: card-based review grid, centered intro, mobile responsive.

### Git / GitHub state (2026-12-01)

- Local commit exists: `4d15e44` "Product Photo Studio Day 1-2: module, generation, review workflow" (18 files, no secrets, no local-only files).
- GitHub CLI `gh` is installed but the `marcuschock-bot` token is invalid/expired and the sandbox cannot resolve `api.github.com` (no network).
- The repo has NOT been created/pushed yet. Next agent or user should run `gh auth login -h github.com` (as `marcuschock-bot`), then `gh repo create marcuschock-bot/product-photo-studio --private --source=. --remote=origin --push`.

### Company-grade polish (2026-12-01)

Module hardened for distribution:

- `product_photo_studio.permissions.yml`: three proper permissions (use / review / administer) with `restrict access` on admin.
- Routes now use those permissions instead of `access content` / `administer site configuration`.
- README.md: install steps, API key setup (DDEV + Apache), permissions table, model recommendations.
- CHANGELOG.md: 1.0.0-alpha1 notes + known limitations.
- `.info.yml`: version `1.0.0-alpha1`, package `Media`.
- Admin navigation: review queue link under Content, "Generate a studio photo" action button.
- Installable archive built at `/tmp/product_photo_studio-1.0.0-alpha1.tar.gz` for upload via Extend → Install new module.

### 1.0.0-alpha2 (2026-12-01): review queue precision

- New `field_studio_generated` boolean on image media (install hook + update_1001 for existing sites).
- Generated media set the flag at creation; the review queue filters on it, so it shows only Product Photo Studio drafts even on busy sites.
- Archive rebuilt: `/tmp/product_photo_studio-1.0.0-alpha2.tar.gz`.

### Furniture-aware generation (2026-12-03)

The vision analysis now identifies furniture type (bed/sofa/cabinet/mattress/chair/table) and names parts (headboard, footboard, armrest, drawer face). Each type gets a dedicated fidelity rule in the prompt: beds preserve length-to-width ratio, mattress thickness, headboard silhouette, leg placement; sofas preserve seat count, arm shape, cushion arrangement; cabinets preserve drawer/door counts; mattresses preserve quilting and labels. Media titles and filenames now carry furniture type + view (e.g. "bed front").

### Upload fix (2026-12-03)

Re-uploading the same filename (WhatsApp images reuse names) failed with 'already exists' because all uploads shared one temporary directory. The upload location is now a unique per-session subdirectory, so the same file can be uploaded any number of times.

### Visual review + model switch (2026-12-03)

- Uncommitted local work integrated: automated visual review (before/after comparison via the description provider with retry-on-defect), 4K PNG post-processing via GD, per-MIME upload headers.
- "Automated visual review was inconclusive" warning is expected behavior when the comparison model cannot give a confident pass/fail — it routes the draft to human review rather than guessing. It appears when ILMU's vision model returns an ambiguous verdict or the API call fails.
- Default image model switched to GPT Image 2.5 (gptimage) — requires a paid Pollinations balance. Klein remains available as the free option. Change models at /admin/config/media/product-photo-studio.

### OpenAI provider adapter (2026-12-04)

- `editImage()` now detects the provider from the base URL: `api.openai.com` uses the current JSON contract (`images: [{image_url}]` data-URI, size 3840x2160, quality high); Pollinations and other OpenAI-compatible providers keep the multipart form contract.
- Model dropdown now offers `gpt-image-2.5-sunburst` (edit precision), `gpt-image-2.5-flare` (fast), plus the Pollinations models. Default is sunburst.
- To use OpenAI: base URL `https://api.openai.com/v1`, model `gpt-image-2.5-sunburst`, key env `OPENAI_API_KEY`. Requires a paid OpenAI account.
- Pollinations remains fully functional as fallback: base URL `https://gen.pollinations.ai/v1`, model `klein` for free tier.

### 200mm lens simulation (2026-12-04)

The base prompt now explicitly replicates a 200mm telephoto on full-frame from 6-10m away: strong perspective compression, near-equal scale for equal-length edges, minimal converging verticals, and only subtle depth cues — the flat, honest catalog-elevation look of long-lens furniture photography.
