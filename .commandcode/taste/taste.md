# Taste

## Workflow

- Expects changelog entries to accompany code changes: when a change is made and about to be committed, add an entry to `CHANGES.md` under `[unreleased]` without being asked (corrected the assistant for committing without one). Confidence: 0.6
- When asked to clean up coding standards, wants the entire repo's phpcs findings fixed (including pre-existing ones), not just the ones introduced by the current change — scoping the run to changed files/directories drew a "fix all phpcs findings" correction. Confidence: 0.7

## Architecture

- When adding functionality that already exists in the sister plugin Git Updater, prefers reusing its classes (e.g. `Fragen\Git_Updater\Icons`) and matching its conventions (markup, sizing, CSS classes) rather than vendoring a local copy or inventing a new approach. Confidence: 0.6
