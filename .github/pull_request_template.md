## Summary

<!-- What changed, and why. -->

## Actor-Critic Protocol

Mandatory ([PROTOCOL.md](https://github.com/ArtaQuest/artasite/blob/main/PROTOCOL.md)). The actor is a builder. The critic is a
different critic-manager or Neon, and never the actor. Nothing merges, deploys, or
publishes until the critic approves and every MUST is fixed. The same critic
re-verifies the fix round. Leave no field blank. CI passes SHIP, Approve, or FIX-THEN-SHIP only when All MUSTs fixed is yes. Reject, pending, a blank verdict, any other MUSTs value, and a critic who is the actor fail.

- **Actor:**
- **Critic:**
- **Critic verdict / score:** <!-- SHIP, Approve, or FIX-THEN-SHIP, then the score. Reject and pending fail. -->
- **All MUSTs fixed:** <!-- yes -->

## How this was checked

<!-- What you ran, and what happened. Code changes: `tools/preflight.sh`. -->
