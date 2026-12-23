## Folders and categories

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/library/folders` | `library.view` |
| POST | `/library/folders` | `library.create` |
| PATCH | `/library/folders/{folder}` | `library.edit` |
| DELETE | `/library/folders/{folder}` | `library.delete` |
| GET | `/library/categories` | `library.view` |
| POST | `/library/categories` | `library.create` (organization-wide) |
| PATCH | `/library/categories/{category}` | `library.edit` (organization-wide) |
| DELETE | `/library/categories/{category}` | `library.delete` (organization-wide) |

**Folders** are a tree (`parent_id`), at most 6 levels deep. A folder can sit in a program: its subfolders and items are
then in that program too. An organization-level folder needs the permission across the organization; a program folder,
in that program. Names are unique among siblings (case is ignored). Only an empty folder can be deleted.

**Categories** are one flat list per organization (Policies, Finance, Onboarding...). Deleting a category keeps its items,
without a category.

### The folder object

| Field | Type | Description |
|---|---|---|
| `id` | integer | |
| `name` | string | At most 120 |
| `description` | string\|null | At most 500 |
| `parent_id` | integer\|null | |
| `program` | object\|null | `{ id, name }` |
| `items_count` | integer | Items in it that your scope reaches |

### GET /library/folders

Every folder you can see, by name: `{ items: [folder, ...] }`. Build the tree from `parent_id`.

### POST /library/folders

```http
POST /api/v1/library/folders
{ "name": "Week 1", "parent_id": 7, "description": "Induction" }
```

```json
{ "success": true, "message": "Saved.", "data": { "id": 9, "name": "Week 1", "description": "Induction", "parent_id": 7, "program": null, "items_count": 0, "created_at": "23/12/2026 10:15:00", "updated_at": "23/12/2026 10:15:00" } }
```

`PATCH` takes `name`, `description` and `parent_id` (moving it; `null` for the top). A folder's program does not change.

### Categories

`GET` returns `{ items: [{ id, name, items_count }] }`. `POST` and `PATCH` take `{ name }` (at most 80, unique).
`DELETE` returns `{ items_updated: 3 }`.

| Status | `code` | When |
|---|---|---|
| 422 | `name_taken` | A folder with this name is already there, or the category exists |
| 422 | `folder_loop` | Moving a folder inside itself |
| 422 | `too_deep` | More than 6 levels |
| 422 | `folder_not_empty` | Deleting a folder that has items or subfolders |
