# Changelog

## Unreleased

### Feature

- Add five text entrances with per-character timing in the editor preview, timeline and published slider.
- Let letters fly in from any of the four screen edges with an optional bounce.

### Bugs

- Prevent delayed save responses from overwriting the version or recovery state of a newly opened slider.

- Keep letter spacing and line breaks stable when fly-in, wave and pop animations finish. Restore responsive text if the slider width or font metrics change during playback or the start delay.
- Preserve connected letters in scripts such as Arabic by fading the full text layer for fly-in, wave and pop.

### Other topics

- Reuse published slider data and asset lookups within each request. Load slider summaries in batches for the editor and The7.
- Speed up editor gestures with frame-based previews and a single update for selected layers. Batch validation and local recovery writes while editing.
- Check the effect editor warning after deferred parameter validation completes.

- Synchronize the editor browser test with link validation when correcting a rejected URL.
- Update development dependencies to resolve npm audit findings in cross-spawn, glob, and minimatch.
- Add an English user guide covering installation, editing, responsive layouts, playback/effects, local fonts, slider packages and troubleshooting, with local search and a documentation build/deployment workflow.

Historical release changes are not assigned here: the existing version tag does not include detailed release notes.
