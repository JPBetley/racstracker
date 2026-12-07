# RACS Tracker

Tracks an alliance's weekly VS performance and plans who conducts the alliance train each day.

## Language

### The alliance

**Alliance**:
The in-game group of players this app tracks.
_Avoid_: Guild, clan, team (for the in-game group)

**Member**:
An in-game player on an Alliance's roster.
_Avoid_: Player, team member, user

**Position**:
A Member's in-game standing within the Alliance, one of R1 through R5.
_Avoid_: Rank, role

**Inactive Member**:
A Member who has left the Alliance roster but whose history is kept.
_Avoid_: Deleted member, removed member

**Roster**:
The Alliance's current Members; Inactive Members are not on it.

**Alias**:
Any other name a Member is known by: a past in-game name, a nickname, or a common misreading.
_Avoid_: Nickname, old name

**Game Account**:
The in-game account an Alliance lends the app so it can Sync; it is bound to one Team.
_Avoid_: Bot, login

### VS

**VS Week**:
The game's six-day alliance duel, running Monday through Saturday. Sunday follows it as the day its results, including the MVP, are known.
_Avoid_: Week (unqualified), duel week

**VS Score**:
One Member's total VS points for one VS Week.
_Avoid_: Score (unqualified), points

**VS Minimum**:
The VS Score every Member of the Alliance is expected to reach each VS Week.

**Rank**:
A Member's placement on a VS Week leaderboard.
_Avoid_: Position (for leaderboard placement)

**MVP**:
The Member the game declares top performer of a VS Week; not necessarily the highest VS Score.

### The train

**Conductor Assignment**:
One Member assigned to conduct the alliance train on one specific day. The game assigns conductors daily; since December 2026 there are at most two per day (before then, one), and a Member conducts at most once per day.
_Avoid_: Train assignment, driver

**Train Week**:
A planning convention, not a game concept: the Conductor Assignments for seven consecutive days planned together, running Sunday through Saturday, two per day. It starts on Sunday because that is when the previous VS Week's results are known: Sunday's first assignment goes to the MVP, and every other slot is filled from the Members eligible for the train.
_Avoid_: Week (unqualified), conductor week

**Conductor Eligibility**:
Whether a Member may be given a Conductor Assignment in a Train Week: their VS Score for the VS Week just ended meets the Alliance's train requirement, and, when the Alliance requires it, they took part in Desert Storm.

**Desert Storm**:
A separate weekly in-game alliance event, referenced only as a Conductor Eligibility condition.

### Getting data in

**Sync**:
Pulling data directly from the game, such as the Roster or a VS Week's VS Scores.
_Avoid_: Fetch, scrape

**Import**:
Bringing in data a User supplies, such as screenshots of the Weekly Rank screen or a pasted roster.
_Avoid_: Upload

### The app

**Team**:
The app's workspace for exactly one Alliance; it is what Users share and hold permissions on.
_Avoid_: Alliance (for the workspace)

**User**:
A person who logs in to the app.
_Avoid_: Member, account

**Membership**:
A User's belonging to a Team, carrying a Role.

**Role**:
A User's permission level on a Team: Owner, Admin, or Member Role. Always say "Member Role" in full; a User holding it is not a Member.
_Avoid_: Position
