# Glossary

Terms PERSCOM uses in its interface, API, and code. They are fixed for every organization and
chosen to read naturally to military, public safety, and simulation units alike.

## Operations

**Operation.** An optional grouping of evolutions with a shared purpose, such as a deployment, a
campaign, an incident response, or a training cycle. An operation rolls up its evolutions, their
reports, and attendance.

**Evolution.** A single dated activity a unit carries out: a drill, an exercise, a callout, a
patrol. An evolution is a business record that decorates one scheduled event. It names the units
taking part and the record it produces. PERSCOM does not use "mission" for this.

**Evolution Catalog.** The admin-managed list of pre-defined evolutions. An entry carries the
objective, default duration, the record produced, and the competencies and credentials granted.

**Ad-hoc evolution.** An evolution scheduled without a catalog entry.

**Participating unit.** A unit named on an evolution. Its members are invited and expected on the
roll.

## Reporting

**After-Action Report (AAR).** The structured report filed after an evolution or course session.
It has four sections (Objective, Summary, Sustain, Improve) and a roll.

**Sustain.** What went well and should be repeated.

**Improve.** What should change next time.

**Roll.** The account of each expected member for one evolution: Present, Excused, or Absent.

**Excused.** Absent with leave. It never counts toward absence follow-up.

**Absent.** Absent without leave. It counts toward consecutive absences.

**Report mode.** Whether an evolution takes one AAR per participating unit, a single AAR for the
whole evolution, or no report at all.

**Reviewed.** The state of an AAR after a leader above its author has read and accepted it.

**Derived record.** A training, combat, or service record created for a member because they were
Present at an evolution.

**Absence follow-up.** What PERSCOM does about unexcused absences: notifying the member, notifying
their leadership after consecutive absences, and optionally changing the member's status.

## Training

**Course.** An official, admin-defined curriculum of catalog evolutions, with the qualifications
granted for completing it.

**Course session.** A scheduled sitting of a course. It decorates one event, names its
instructors, and records which curriculum evolutions were performed.

**Result.** A student's outcome for a course session: Passed, Failed, Excused, or No-Show.

## Chain of Command

**Leadership position.** A position flagged as leadership. A member holding one in a unit leads
that unit.

**Chain of command.** The leaders of a unit followed by the leaders of each parent unit above it.
PERSCOM uses it to decide who may file, review, and read reports, and who is notified.

**Staff permission.** A role permission that lets a member act for any unit, for example an
operations or training officer.

## Scheduling

**Event.** A scheduled entry on a calendar, with RSVPs and check-in. An event belongs to the
scheduling domain and knows nothing about operations.

**Occurrence.** One date of a repeating event.

**Decorate.** A business record (an evolution or a course session) attaching to an event by
holding its `event_id`, without changing the event.
