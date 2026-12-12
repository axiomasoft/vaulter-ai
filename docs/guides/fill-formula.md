# Review a formula fill

Use `sheet.fill_formula@1` for subtraction and `@2` for addition. The table read
must cover the entire selection on one page. Include both operand columns.
For addition, include the destination too and select rows explicitly. A
filtered read cannot authorize `current_rows`.

| Selection | During review and commit |
| --- | --- |
| `fixed_members` | Stable row IDs stay selected through insertion or movement. An unrelated new row receives no formula. |
| `current_rows` | The ordered table membership must still match. On `scope_changed`, reread the unfiltered table and prepare a fresh proposal. |

The card lists the selected IDs, batch size, prior destination content, formula
and arithmetic result. Addresses refer to the displayed snapshot. At commit
Sheets resolves the IDs again and builds the expressions at their new
coordinates. The preview is arithmetic on the selected operands. Read the
owner receipt and verify the calculated values for the actual result.
Existing proposals without prepared coordinates still use the template view.

A host can supply `ResourceEntry::metadata['protected_formula_rows']` from its
trusted resource directory. Map each table ID to a list of stable row IDs,
for example `['costs' => ['approved-invoice']]`. Apply the same restrictions
on every fresh edit lookup. Only selected IDs appear in the preview.
A protected destination blocks the entire proposal, including its other rows.
The human can reject it and prepare a narrower selection. Automatic preparation
refuses the batch. Keep owner-side write policy in place for non-AI clients.

The review checks live document metadata, current permissions and host locks.
After a workbook change it rereads the chosen operand and destination cells.
A changed operand formula, value, destination, schema, generation or mode
requires a new comparison. Neither client retries nor reconnection may convert
a journal workbook to snapshot mode. After a lost commit response request
status using the original command ID before deciding on a new operation.
Drain pending proposals before rolling back a deployment with protected rows.
