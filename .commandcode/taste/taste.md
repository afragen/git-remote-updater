# Taste

## Workflow

- Expects changelog entries to accompany code changes: when a change is made and about to be committed, add an entry to `CHANGES.md` under `[unreleased]` without being asked (corrected the assistant for committing without one). But skip the changelog when the change belongs to a release that hasn't been tagged yet and is already covered by the pending version (told the assistant not to log an asset restore because "we will keep it in 4.0.0 since this hasn't been tagged"). Confidence: 0.7
- When asked to clean up coding standards, wants the entire repo's phpcs findings fixed (including pre-existing ones), not just the ones introduced by the current change — scoping the run to changed files/directories drew a "fix all phpcs findings" correction. Confidence: 0.7

## Architecture

- When adding functionality that already exists in the sister plugin Git Updater, prefers reusing its classes (e.g. `Fragen\Git_Updater\Icons`) and matching its conventions (markup, sizing, CSS classes) rather than vendoring a local copy or inventing a new approach. Confidence: 0.6
