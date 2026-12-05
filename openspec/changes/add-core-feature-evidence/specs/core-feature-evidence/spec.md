## ADDED Requirements

### Requirement: Order filter panel visibility

The internal order workspace contract SHALL expose the order status, tenant and order type controls when the filter panel opens and hide the panel and its controls when it closes.

#### Scenario: Open and close the order filter

- **GIVEN** a synthetic order workspace with its filter panel closed
- **WHEN** the operator opens the filter panel
- **THEN** the panel is visible and the order status, tenant and order type controls are visible
- **WHEN** the operator closes the filter panel
- **THEN** the panel is hidden and none of its controls are visible

### Requirement: Article branch selection

The internal article workspace contract SHALL expand the newly opened article's branch, collapse the previously expanded branch and retain the previously opened article in the workspace.

#### Scenario: Open a second article

- **GIVEN** synthetic article A is open with its branch expanded
- **WHEN** the operator opens synthetic article B in the same workspace
- **THEN** B's branch is expanded, A's branch is collapsed and both articles are present

### Requirement: Independent function evidence

The core feature inventory SHALL identify each behavior, its source and evidence status, its public REST coverage and its own synthetic application-contract test independently of backup data.

#### Scenario: Assess one behavior

- **WHEN** a maintainer verifies either workspace transition
- **THEN** the maintainer records the result against that function's test and preserves each function's independent source evidence status
