# Changelog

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

- Review queue shows all unpublished image media, not only Product Photo Studio drafts
- One reference photo per generated image; multi-angle fusion is future work
