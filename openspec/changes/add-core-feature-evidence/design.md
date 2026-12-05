## Function inventory

| Function | Source and evidence status | Public REST operation | Application-contract test |
| --- | --- | --- | --- |
| Open and close the order filter panel | Functional inventory, `analysis/reports/02-funktionsinventar.md`, lines 3–7. Validated UI observation. | None identified | `tests/Feature/OrderFilterPanelTest.php` |
| Open a second article in the workspace | Article variant tabs guide, `docs/01-artikel`, lines 54–66. Documented workspace behavior. | None identified | `tests/Feature/ArticleWorkspaceTest.php` |

Reviewed research D-18108bd77f60a080 reports a scoped search of 1,922 public operations in `rest-compatibility.json`. The order-list operation describes filtering results. The transition evidence comes from the two sources above. Exact public manual subsections remain unknown.

## Application contract

An internal caller holds one instance per authorized workspace interaction. The order panel reports visibility and visible control names. The article workspace accepts an opaque identifier for an article already available to the caller, tracks open articles and reports which branch is expanded. Reopening an article selects the existing entry. Each instance holds its own state in memory.

This package covers current-workspace behavior. Persistence after reload or across sessions is unknown. Neither transition requires a table lookup, dump mapping, authenticated HTTP operation or new permission.
