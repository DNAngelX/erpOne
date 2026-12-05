## 1. Application contracts

- [x] 1.1 Record the two inventory entries with their separate source status and REST coverage.
- [x] 1.2 Register the internal Workspace module and implement both current-workspace transitions.

## 2. Verification

- [x] 2.1 Order filter. Standalone PHP assertions passed for the initially hidden panel, all three visible controls after opening, and the hidden panel and controls after closing.
- [x] 2.2 Article workspace. Standalone PHP assertions passed for expanded A, then expanded B with collapsed A retained. Reselecting A preserved both entries.
- [ ] 2.3 Run the pinned Pest suite and strict OpenSpec validation in the isolated release gate.

Both standalone checks also confirmed that a second workspace instance kept its own state. PHP syntax checks passed for the module, registrar and tests. The worker's static check confirmed the delta structure and inventory test paths. The pinned Composer and npm dependencies are available at the release gate.
