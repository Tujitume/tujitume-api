## Work: assignments, availability, sessions, materials

| Method | Endpoint | Needs |
|---|---|---|
| POST | `/trainers/{trainer}/assignments` | `providers.assign` |
| DELETE | `/trainers/{trainer}/assignments/{assignment}` | `providers.assign` |
| PUT | `/trainers/{trainer}/availability` | `providers.edit` |
| GET | `/trainers/{trainer}/sessions` | `providers.view` |
| GET | `/trainers/{trainer}/materials` | `providers.view` |
| POST | `/trainers/{trainer}/materials` | `providers.edit` |
| DELETE | `/trainers/{trainer}/materials/{material}` | `providers.edit` |
| GET | `/trainers/{trainer}/materials/{material}/download` | `providers.view` |

Assignments, deliverables and contracts need an accepted trainer (`not_active` while invited).

### Assignments

| Parameter | Type | Rules |
|---|---|---|
| `program_id` | integer | Required, one of your organization's programs |
| `cohort_id` | integer | Optional, a cohort of that program (Cohort Management) |
| `role` | string | `lead` (default), `co_facilitator`, `guest` |
| `starts_on`, `ends_on` | date `Y-m-d` | Optional; the end not before the start |
| `note` | string | Optional, at most 500 characters |

```json
{
  "success": true,
  "message": "Assigned.",
  "data": {
    "id": 8, "trainer_id": 3, "program": { "id": 12, "title": "Youth Agri Fund" }, "cohort": { "id": 4, "name": "Nakuru 2027" },
    "role": "lead", "starts_on": "2027-01-10", "ends_on": "2027-03-10", "note": null, "created_at": "23/12/2026 10:05:00"
  }
}
```

The trainer is told in the app and by email. The same program and cohort twice: `already_assigned` (422). Ending an assignment tells them too. The profile (`GET /trainers/{trainer}`) lists `assignments`.

### Availability

`PUT` replaces everything. Times are `HH:MM` in the trainer's time zone; weekdays are ISO (1 Monday … 7 Sunday).

```http
PUT /api/v1/trainers/3/availability
{
  "timezone": "Africa/Nairobi",
  "slots": [ { "weekday": 1, "starts_at": "09:00", "ends_at": "12:00" }, { "weekday": 3, "starts_at": "14:00", "ends_at": "17:00" } ],
  "exceptions": [
    { "date": "2027-01-04", "available": false, "reason": "Public holiday" },
    { "date": "2027-01-06", "available": true, "starts_at": "13:00", "ends_at": "15:00" }
  ]
}
```

An exception with `available: false` means away all day; `available: true` means only between its times that day. Two slots on one day that overlap: `overlap` (422). Send `"slots": []` to clear.

### Sessions (from the Calendar module)

`GET /trainers/{trainer}/sessions` lists the sessions the trainer facilitates in your organization (drafts left out), with attendance counts:

```json
{
  "items": [
    { "id": 51, "title": "Bookkeeping basics", "starts_at": "20/01/2027 07:00:00", "ends_at": "20/01/2027 09:00:00", "status": "completed",
      "program_id": 12, "cohort_id": null, "location": "Nakuru hall", "format": "physical", "delivered": true,
      "attendance": { "attended": 18, "absent": 2, "total": 20, "rate": 0.9 } }
  ],
  "calendar_connected": true
}
```

`attended` counts present and late; excused people are not counted. Without the Calendar module the list is empty and `calendar_connected` is `false`. Names are not listed here: the session's attendance list is in the Calendar.

### Materials

| Parameter | Type | Rules |
|---|---|---|
| `kind` | string | Required: `link`, `library_item` or `file` |
| `title` | string | Required, at most 160 characters |
| `description` | string | Optional |
| `url` | string | For `link`: an `http(s)` address |
| `library_item_id` | integer | For `library_item`: one of your organization's Library items. Shown as `{ "type": "library_item", "id": 9 }` |
| `file` | file | For `file` (multipart): checked by its real type and scanned for viruses; documents, slides, spreadsheets, images, video, audio |
| `program_id`, `cohort_id` | integer | Optional: what it is for |

Files are refused with `uploads_off` until the virus scanner is set up; `GET .../materials` says `uploads_on`. A file downloads only after it passed the scan (`409 file_not_ready` while scanning, `423 file_blocked` when infected).

### Audit

`trainer_assigned`, `trainer_unassigned`, `trainer_availability_updated` (the slots before and after), `trainer_material_added`, `trainer_material_removed`.

**Example.** Brian teaches on Monday mornings: `PUT .../availability { "slots": [{ "weekday": 1, "starts_at": "08:00", "ends_at": "12:00" }] }`. The Calendar team sees it on his profile when they plan the *Nakuru 2027* sessions, picks him as facilitator, and his sessions then appear under `GET .../sessions` with their attendance.
