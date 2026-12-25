# Operations and After-Action Reports

Design for Operations, Evolutions, Courses, and After-Action Reports. Decided on 2026-12-06. The
terms used here are defined in [GLOSSARY.md](GLOSSARY.md).

## Why

Organizations schedule activities in PERSCOM, take RSVPs, and record attendance, but the loop stops
there. Nothing captures what happened, who accounted for whom, or what follows from an absence.

PERSCOM serves every chain-of-command organization: military, fire, police, emergency management,
and simulation. The feature therefore uses real doctrine and service-neutral language, and it is
built on the chain of command itself.

## Goals

- A leader can schedule an activity, account for their people afterwards, and file a structured
  report in a few minutes.
- Attendance has consequences without manual follow-up.
- Records (training, combat, service) derive from what a unit actually did.
- Official courses grade students and grant qualifications.
- Command can see the roll-up across units and across an operation.

## Out of Scope

- Report In (periodic inactivity check-ins). It reuses the absence escalation built here and is the
  natural next release.
- Equipment and Arma `squad.xml` export.
- Turning an AAR's Improve items into Tasks.
- Per-organization terminology.
- Per-plan feature gating. The feature is included on every plan.

## Domain Model

Scheduling and business are separate domains. An `Event` stays purely a scheduling record and
gains no columns. A business record decorates an event by holding a unique `event_id`, so an event
has at most one decorator, and RSVPs, occurrences, self check-in, and calendar feeds are reused
untouched.

```
Operation (optional)
  └─ Evolution ──decorates──> Event (one dated occurrence)
       ├─ participating Units
       ├─ Catalog Entry (optional template)
       └─ After-Action Report (one per unit, or one for the whole evolution)
            └─ roll ──writes through──> event attendance

Course (official curriculum of Catalog Entries, grants Qualifications)
  └─ Course Session ──decorates──> Event
       ├─ Instructors
       ├─ performed Catalog Entries
       ├─ results roll (Passed, Failed, Excused, No-Show)
       └─ After-Action Report (one, by the instructors)
```

| Model               | Purpose                                                | Managed by           |
|---------------------|--------------------------------------------------------|----------------------|
| `Operation`         | Optional grouping of evolutions with a roll-up page    | Leaders, staff       |
| `EvolutionCatalog`  | Template for an evolution                              | Admins               |
| `Evolution`         | One dated activity decorating one event                | Leaders, staff       |
| `AfterActionReport` | Structured report and roll for an evolution or session | Leaders, instructors |
| `Course`            | Official curriculum and the qualifications it grants   | Admins               |
| `CourseSession`     | A scheduled sitting of a course decorating one event   | Staff, instructors   |

### Evolution Catalog

A catalog entry is a full template: name, description, objective, default duration, the record it
produces on attendance (training, combat, service, or none) with default record text, and the
competencies and credentials it grants. Leaders pick an entry when scheduling, or create an ad-hoc
evolution with no entry.

### Evolutions

- An evolution is a single dated activity. It decorates a one-time event, or one occurrence of a
  repeating event.
- A repeating event can be set to create an evolution for each occurrence automatically from a
  catalog entry, so every drill night gets its own roll and reports.
- An evolution names its participating units, sub-units included. Their members are invited to the
  event and expected on the roll.
- An evolution picks its report mode: one AAR per participating unit, a single AAR for the whole
  evolution, or no report. An evolution with no report keeps the event's Take Attendance action,
  and attendance recorded there creates the record the evolution produces.
- An operation is optional. An evolution can stand alone and be grouped later.

### Leadership and the Chain of Command

PERSCOM has no concept of who leads a unit today. This design adds one:

- A `Position` gains a `leadership` flag.
- A member holding a leadership position in a unit leads that unit.
- Leaders of a parent unit sit above the leaders of its sub-units, following `units.parent_id`.
- When a unit has no leader, review requests and escalations go to the nearest parent unit's
  leaders, then to holders of the staff permission.

The chain of command is a reusable service. AARs are its first consumer; approvals and
notifications elsewhere can adopt it later.

### After-Action Reports

Sections follow standard AAR doctrine: **Objective**, **Summary**, **Sustain**, **Improve**, plus
the **roll**.

| Roll state | Meaning              | Counts as an absence |
|------------|----------------------|----------------------|
| Present    | Took part            | No                   |
| Excused    | Absent with leave    | No                   |
| Absent     | Absent without leave | Yes                  |

- The roll writes through to the event's own attendance (`events_registrations`), which gains an
  `excused` status. There is one source of truth, so promotion eligibility, automations, and
  webhooks that read attendance keep working.
- Self check-ins pre-fill the roll as Present.
- Lifecycle: **Draft → Submitted → Reviewed**. Submitting commits the roll and creates the derived
  records. The next leader up the chain is notified and can mark the report Reviewed with a
  comment, or return it for correction. Review never blocks records.
- The author chooses the record type per evolution when filing, starting from the catalog default.
- Editing a submitted report resyncs the roll and the derived records: records for members no
  longer Present are removed, missing ones are added, and absence escalations are recalculated.
  Every amendment is logged with who and when.

### Derived Records

Members marked Present receive the record the evolution produces. Training records already link to
an event and occurrence. Combat and service records gain a link back to the evolution that produced
them, so a resync can find and remove them.

### Absence Follow-Up

Organization settings:

- Notify a member when they are marked Absent.
- After N consecutive unexcused absences, notify the member's leadership.
- Optionally set a chosen status on the member at that threshold, through a status record so the
  history is kept.

Excused absences never count and break no streak. Each step also fires an automation trigger, so
organizations can add their own rules.

### Courses

- A course is official and admin-defined: a curriculum of catalog entries and the qualifications
  granted on completion.
- A course session decorates one event and names its instructors.
- Instructors mark which curriculum entries were performed and give each student a result: Passed,
  Failed, Excused, or No-Show. Results write through to event attendance like an AAR roll.
- Students who passed receive the record derived from each performed entry, with the instructor
  named on training records.
- The course's qualifications are granted on Passed when the whole curriculum was performed in the
  session.
- A session gets one AAR, written by its instructors.

## Authority and Visibility

| Action                         | Who                                                     |
|--------------------------------|---------------------------------------------------------|
| Manage the catalog and courses | Admins (permission)                                     |
| Schedule an evolution          | Leaders, for their unit and sub-units; staff permission |
| File or amend an AAR           | The unit's leaders and their chain; staff permission    |
| Review or return an AAR        | Leaders above the author; staff permission              |
| Read a submitted AAR           | Members on its roll, the unit's chain, staff permission |
| Read a draft AAR               | Its author and their chain                              |
| Record course results          | The session's instructors; staff permission             |

Existing organizations receive the new permissions through a one-time operation. No position is
flagged as leadership until an admin sets it, so nothing changes for an organization until it opts
in.

## Existing Features

Plain events keep the Take Attendance action and the "creates training record" switch unchanged.
On a decorated event, the AAR or results roll replaces Take Attendance, and records come from the
evolution's settings instead of the event switch. Self check-in still works.

## Surfaces

- **Dashboard:** a new "Operations" sidebar group holding Operations, Evolutions, Courses, and
  After-Action Reports. The catalog and course definitions sit under settings. A member's profile
  shows their evolutions, AARs, and course results.
- **REST API:** Orion resources for operations, evolutions, the catalog, courses, sessions, and
  AARs, each with view, create, update, and delete scopes, documented in the OpenAPI spec.
- **MCP:** the new resources join `ApiResourceRegistry` for read access.
- **Automations and webhooks:** AAR submitted, AAR reviewed, member marked absent, consecutive
  absences reached, and course result recorded.
- **Discord and Slack:** evolution announcements and AAR-submitted notices through the existing
  notification channels.

## Build Order

The work ships as one release. Each step depends on the ones above it:

1. Leadership positions and the chain-of-command service.
2. Evolution catalog.
3. Evolutions decorating events, participating units, and automatic creation for repeating events.
4. Operations and their roll-up page.
5. After-Action Reports: sections, roll write-through with the `excused` status, lifecycle, review,
   and visibility.
6. Derived records and resync, including the evolution link on combat and service records.
7. Absence follow-up settings, notifications, and status escalation.
8. Courses, sessions, results, and qualification grants.
9. REST API, MCP registry, automation triggers, webhooks, and Discord and Slack notices.
10. One-time operation for permissions.

## Documentation Deliverables

- This design and [GLOSSARY.md](GLOSSARY.md).
- `CLAUDE.md` coverage for the new directories, written with the code.
- A guide on docs.perscom.io covering operations, evolutions, AARs, absence follow-up, courses,
  and setting up leadership positions (perscom-docs repository).
- OpenAPI entries for every new endpoint and scope (perscom-docs repository).

## Decisions

| Decision                | Choice                                                      |
|-------------------------|-------------------------------------------------------------|
| Vocabulary              | One fixed, service-neutral set for every organization       |
| Report name             | After-Action Report (AAR)                                   |
| Mission-equivalent name | Evolution                                                   |
| Event relationship      | Decorator holds a unique `event_id`; events gain no columns |
| Operation               | Optional grouping                                           |
| Catalog                 | Full templates; ad-hoc evolutions allowed                   |
| Repeating events        | One evolution per occurrence, created automatically         |
| AAR grain               | Per unit, whole evolution, or none, per evolution               |
| AAR format              | Objective, Summary, Sustain, Improve, and the roll          |
| Roll storage            | Writes through to event attendance; adds `excused`          |
| Roll states             | Fixed: Present, Excused, Absent                             |
| AAR lifecycle           | Draft, Submitted, Reviewed; submit commits records          |
| Corrections             | Edit and resync, with an amendment log                      |
| Record type             | Catalog default, overridable when filing                    |
| Leadership              | `leadership` flag on positions; chain follows unit parents  |
| Authority               | Leaders act for their units; staff permission for any unit  |
| Courses                 | Session lists performed entries; results roll plus one AAR  |
| Absence follow-up       | Built-in settings plus automation triggers                  |
| Plans                   | All plans                                                   |
| Delivery                | One release                                                 |
