# Changelog

## 1.0.0-alpha3 (2026-12-02)

- All presets now produce pure white backgrounds only (no dark/grey/lifestyle)
- New prompts restore badly-angled phone photos: perspective correction, tilt-shift lens simulation, f/8 catalog sharpness
- Three view presets: three-quarter, side, front — all on pure white
- Style reference: professional furniture catalog photography (Harvey Norman Malaysia)

## 1.0.0-alpha2 (2026-12-01)

- Review queue now shows only studio-generated drafts via a dedicated `field_studio_generated` flag on image media
- Granular permissions: use / review / administer
- README, this changelog, and an installable archive

## 1.0.0-alpha1 (2026-12-01)

First working release.

- Phone-friendly upload form with multi-photo support
- Four studio presets: Neutral, Dark premium, Lifestyle, Pure white
- AI image generation via OpenAI-compatible edits endpoint (Pollinations default)
- AI product descriptions via ILMU/OpenAI-compatible chat with vision
- Measurements passed to the description model with strict "no invented numbers" instruction
- WordPress-style draft review queue before publishing to the Media Library
- Role-based permissions: use, review, administer
- API keys read from environment variables only — never stored in the database

### Known limitations

- One reference photo per generated image; multi-angle fusion is future work
