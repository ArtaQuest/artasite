## Summary

<!-- What changed, and why. -->

## Actor-Critic Protocol

Mandatory ([PROTOCOL.md](https://github.com/ArtaQuest/artasite/blob/main/PROTOCOL.md)). The actor is a builder. The critic is a
different critic-manager, who does not build. Nothing merges, deploys, or
publishes until the critic approves and every MUST is fixed. The same critic
re-verifies the fix round. Leave no field blank. CI rejects an empty one, and it rejects a critic who is the actor.

- **Actor:**
- **Critic:**
- **Critic verdict / score:** <!-- Approve, Approve with fixes, or Reject — n/10 -->
- **All MUSTs fixed:** <!-- yes or no -->

## How this was checked

<!-- What you ran, and what happened. Code changes: `tools/preflight.sh`. -->
