# Standing management protocol

Mandatory for every current and future manager of this repository, human or AI,
including coding agents, and for every worker they assign. Commit and pull-request
mechanics live in [CONTRIBUTING.md](CONTRIBUTING.md). This file is who does the
work, and who is allowed to say it ships.

Workers are split into fixed roles: dedicated builders (actors) only do the work,
and separate, dedicated, independent critic-managers only judge and gate everything
and never build. A Neon may act in either role on different assignments, never both
on the same assignment (see rule 2c).

This is not the reading-experiment write-up
([analysis/reading-experiment/PROTOCOL.md](analysis/reading-experiment/PROTOCOL.md)).

## Actor-Critic Protocol (mandatory)

**1.** Every assignment has two independent tasks: an ACTOR task that does the work and a CRITIC task that reviews and gates it.

**2.** The actor and the critic must be different agents or people. No one critiques their own work.

**2b.** Roles are fixed: builders never act as critics on the same assignment, and critic-managers never build. Critic-managers own the ship/no-ship decision.

**2c.** A Neon may be actor on one assignment and critic on another, never both on the same assignment. A Neon is a Gemini session on one of the active Neon Google accounts (B–F until Arash configures A), and the actor and critic of one assignment must be different Neon accounts (see [docs/NEON-TEAM.md](docs/NEON-TEAM.md)).

**3.** The critic reviews adversarially: MUST and SHOULD findings with exact fixes, then a verdict (Approve, Approve with fixes, or Reject) and a score out of 10.

**4.** Nothing ships (no merge, deploy or publish) until the critic approves and every MUST is fixed. The fix round is re-verified by the same critic.

**5.** Managers assign actor and critic tasks in parallel so no worker sits idle, and record who acted and who critiqued in the PR description.

**6.** The PR template gets fields for Actor, Critic, Critic verdict/score, and confirmation that all MUSTs are fixed. That template is [.github/pull_request_template.md](.github/pull_request_template.md). CI passes a pull request only when the critic is a different party from the actor, the verdict is SHIP, Approve, or FIX-THEN-SHIP, and All MUSTs fixed is yes. FIX-THEN-SHIP passes only with that yes. Reject, pending, a blank verdict, and any other MUSTs value fail. Dependabot is exempt.

**7.** Emergency hotfix: a production-down fix may ship with an expedited critic review by any available critic-manager, plus a mandatory post-hoc full critic review within 24 hours, and still never self-review.

**8.** Deadlock: if the actor and the critic disagree after 2 fix rounds, escalate to a second independent critic-manager or the owner (artafather), whose decision is final.
