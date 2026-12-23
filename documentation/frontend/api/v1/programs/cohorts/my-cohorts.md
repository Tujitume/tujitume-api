## My cohorts (participants)

| Method | Endpoint | Needs |
|---|---|---|
| GET | `/my/cohorts` | signed in; Cohort Management on for the organization |

The signed-in person's own cohorts (as a participant), current first, then past ones. Only organizations where Cohort
Management is on are listed. Staff appear by name and role only, and the organization's reason for a removal is never
shown.

```json
{
  "success": true,
  "message": "Your cohorts.",
  "data": {
    "items": [
      {
        "id": 21,
        "active": true,
        "joined_at": "23/12/2026 10:15:02",
        "left_at": null,
        "application_id": 31,
        "workspace": { "available": true, "application_id": 31 },
        "cohort": {
          "id": 4, "name": "Nakuru intake", "description": "Farmers around Nakuru, first year.",
          "status": { "value": "active", "label": "Active", "color": "success" },
          "starts_on": "01/02/2027", "ends_on": "30/06/2027"
        },
        "program": { "id": 12, "title": "Youth Agri Fund 2027" },
        "organization": { "id": 3, "name": "Green Future Foundation" },
        "staff": [{ "name": "Otieno Kamau", "role": "Facilitator" }]
      }
    ]
  }
}
```

`workspace.available` is true once the application is awarded (awarded, in monitoring or completed): the participant's
own deal room (`/dashboard/entrepreneur/programs-dealroom/{application id}`) is open. Before that it is false.

The route answers `404` while the platform switch is off. With the switch on, a person in no cohort gets an empty list.

**Example.** Grace opens **My cohorts** on her dashboard: *Nakuru intake*, Youth Agri Fund 2027, 1 Feb to 30 Jun 2027,
facilitator Otieno Kamau. Her funding and monitoring stay in her Programs Deal Room as before.
