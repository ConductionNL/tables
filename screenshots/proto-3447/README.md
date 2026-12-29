# Screenshots for #3447, the related rows widget

- `related-rows-1280.png`, `related-rows-360.png`: direction `in`, the rows that point at the open row, with the count.
- `related-rows-edit-owner-1280.png`, `related-rows-edit-owner-360.png`: direction `in` for the owner of the table with the relation column, with the picker and the remove action.
- `related-rows-edit-reader-1280.png`, `related-rows-edit-reader-360.png`: the same for a reader of that table, without the picker or the remove action.
- `out-direction-1280.png`, `out-direction-360.png`: direction `out` on an order's row address (application `crm`, page Order, source customers). It lists Acme, the customer the order's own Customer column points at, with the count, the picker and the remove action for the owner of the orders table. No horizontal scroll at either width.
- `both-directions-1280.png`, `both-directions-360.png`: direction `both` on a self-relation (table tasks, column Blocks) at the row Design. Build points at Design (incoming) and Design points at Test (outgoing), so both are listed and counted once each. Read only: no picker and no remove action, because a picked row could go either way. No horizontal scroll at either width.
