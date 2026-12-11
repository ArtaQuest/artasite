#!/usr/bin/env python3
"""Fail a pull request that is not ready to merge under the actor-critic protocol.

Required fields: Actor, Critic, Critic verdict/score, All MUSTs fixed.
The critic must be a different party from the actor.

A merge-ready verdict is SHIP, Approve, or FIX-THEN-SHIP. Reject, pending,
and a blank verdict fail. FIX-THEN-SHIP passes only when All MUSTs fixed is
yes. Any other value of All MUSTs fixed fails.

Labels accept bold and plain forms, any case, and extra whitespace:
  **Critic:** x
  **Critic**: x
  Critic: x

A blank value, or a value that is only an HTML comment, counts as missing.
Dependabot is exempt: it opens dependency PRs and does not follow the template.

  python3 tools/pr-protocol-check.py --self-test
  PR_BODY=... PR_AUTHOR=... python3 tools/pr-protocol-check.py

Exit 0 = pass. Exit 1 = the body does not satisfy the protocol.
"""

import os
import re
import sys

COMMENT = re.compile(r"<!--.*?-->", re.DOTALL)
# List marker, then optional bold stars on either side of the label, then a colon.
# "**Critic:** x", "**Critic**: x", and "Critic: x" are the same field.
FIELD = r"(?im)^[ \t]*[-*]*[ \t]*\**[ \t]*{label}[ \t]*\**[ \t]*:[ \t]*(.*?)\s*$"
LABELS = {
    "actor": r"actor\b",
    # "Critic verdict" is a different field. Do not let it fill Critic.
    "critic": r"critic\b(?![ \t]+verdict\b)",
    "verdict": r"critic[ \t]+verdict(?:[ \t]*/[ \t]*|[ \t]+)score\b",
    "musts": r"all[ \t]+musts[ \t]+fixed\b",
}
TITLES = {
    "actor": "Actor",
    "critic": "Critic",
    "verdict": "Critic verdict/score",
    "musts": "All MUSTs fixed",
}
# A trailing score is not part of the verdict word. "Approve, 9/10" and
# "FIX-THEN-SHIP 8.5" are those verdicts.
SCORE = re.compile(
    r"\s*[,;|/:-]*\s*\d+(?:\.\d+)?(?:\s*/\s*\d+)?\s*$"
)
PASS_VERDICTS = {"ship", "approve", "approved"}
FIX_VERDICT = "fix-then-ship"


def norm(value):
    return " ".join(value.casefold().split())


def dependabot(author):
    # The GitHub login, not a prefix. A person whose name merely starts with
    # the word is not the bot, and their pull request still needs the fields.
    name = (author or "").strip().casefold()
    return name in {"dependabot[bot]", "dependabot-preview[bot]", "dependabot"}


def clean_value(raw):
    return re.sub(r"\*+", "", raw).strip()


def fields(body):
    text = COMMENT.sub("", body or "")
    found = {}
    for key, label in LABELS.items():
        match = re.search(FIELD.format(label=label), text)
        if not match:
            found[key] = None
            continue
        found[key] = clean_value(match.group(1))
    return found


def verdict_token(value):
    text = norm(value).replace("–", "-").replace("—", "-")
    text = SCORE.sub("", text).strip(" \t,;|/:-")
    text = re.sub(r"[\s_]+", "-", text)
    text = re.sub(r"-+", "-", text).strip("-")
    return text


def verdict_problem(value):
    token = verdict_token(value)
    if token in PASS_VERDICTS or token == FIX_VERDICT:
        return None
    shown = " ".join(value.split())
    return f"Critic verdict/score does not pass ({shown})"


def problems(body, author=""):
    if dependabot(author):
        return []
    got = fields(body)
    bad = []
    for key in ("actor", "critic", "verdict", "musts"):
        value = got[key]
        title = TITLES[key]
        if value is None:
            bad.append(f"missing {title}")
        elif not norm(value):
            bad.append(f"{title} is blank")
        elif key == "verdict":
            problem = verdict_problem(value)
            if problem:
                bad.append(problem)
        elif key == "musts" and norm(value) != "yes":
            bad.append("All MUSTs fixed is not yes")
    actor = got["actor"]
    critic = got["critic"]
    if actor and critic and norm(actor) and norm(actor) == norm(critic):
        bad.append("Critic is the same as Actor")
    return bad


def emit(message):
    if os.environ.get("GITHUB_ACTIONS"):
        # Annotation text is one line. Newlines would break the command.
        print("::error::" + message.replace("\n", " "))
    else:
        print(message, file=sys.stderr)


def form(actor="**Actor:** Ada", critic="**Critic:** Grace",
         verdict="**Critic verdict / score:** Approve, 9/10",
         musts="**All MUSTs fixed:** yes"):
    return f"{actor}\n{critic}\n{verdict}\n{musts}\n"


FILLED = form()
NOT_YES = "All MUSTs fixed is not yes"


def self_test():
    cases = [
        ("filled", FILLED, "", []),
        ("slash without spaces", form(verdict="**Critic verdict/score:** Approve, 9/10"), "", []),
        ("ship", form(verdict="Critic verdict / score: SHIP"), "", []),
        ("ship with score", form(verdict="Critic verdict / score: SHIP 10/10"), "", []),
        ("fix-then-ship with yes", form(verdict="**Critic verdict / score:** FIX-THEN-SHIP, 8.5/10"), "", []),
        ("fix then ship words", form(verdict="Critic verdict / score: fix then ship"), "", []),
        ("approved", form(verdict="Critic verdict / score: Approved"), "", []),
        ("same person, different case", form(critic="**Critic:**  ada "), "", ["Critic is the same as Actor"]),
        ("reject", form(verdict="**Critic verdict / score:** Reject"), "", ["Critic verdict/score does not pass (Reject)"]),
        ("pending verdict", form(verdict="Critic verdict / score: pending"), "", ["Critic verdict/score does not pass (pending)"]),
        ("approve with fixes", form(verdict="Critic verdict / score: Approve with fixes"), "", ["Critic verdict/score does not pass (Approve with fixes)"]),
        ("fix-then-ship but musts no", form(verdict="Critic verdict / score: FIX-THEN-SHIP", musts="All MUSTs fixed: no"), "", [NOT_YES]),
        ("fix-then-ship but musts pending", form(verdict="Critic verdict / score: FIX-THEN-SHIP", musts="All MUSTs fixed: pending"), "", [NOT_YES]),
        ("ship but musts no", form(verdict="Critic verdict / score: SHIP", musts="**All MUSTs fixed:** no"), "", [NOT_YES]),
        ("musts pending", form(musts="**All MUSTs fixed:** pending"), "", [NOT_YES]),
        ("musts extra words", form(musts="All MUSTs fixed: yes — re-verified"), "", [NOT_YES]),
        ("musts yes any case", form(musts="all musts fixed : YES"), "", []),
        ("bold colon inside", form(critic="**Critic:** Grace"), "", []),
        ("bold colon outside", form(critic="**Critic**: Grace"), "", []),
        ("plain critic", form(critic="Critic: Grace"), "", []),
        ("critic case and whitespace", form(critic="  CRITIC  :   Grace  "), "", []),
        ("plain actor", form(actor="Actor: Ada"), "", []),
        ("bold actor colon outside", form(actor="**Actor**: Ada"), "", []),
        ("actor case and whitespace", form(actor="  actor  :  Ada "), "", []),
        ("verdict colon outside bold", form(verdict="**Critic verdict / score**: Approve"), "", []),
        ("verdict plain and spaced", form(verdict="  critic   verdict / score  :  Approve  "), "", []),
        ("musts colon outside bold", form(musts="**All MUSTs fixed**: yes"), "", []),
        ("prose does not count as critic", form(critic="The critic: Grace"), "", ["missing Critic"]),
        ("blank template", """\
- **Actor:**
- **Critic:**
- **Critic verdict / score:** <!-- Approve, Approve with fixes, or Reject — n/10 -->
- **All MUSTs fixed:** <!-- yes or no -->
""", "", ["Actor is blank", "Critic is blank", "Critic verdict/score is blank", "All MUSTs fixed is blank"]),
        ("no fields", "Just a summary.\n", "", ["missing Actor", "missing Critic", "missing Critic verdict/score", "missing All MUSTs fixed"]),
        ("empty", "", "", ["missing Actor", "missing Critic", "missing Critic verdict/score", "missing All MUSTs fixed"]),
        ("pending verdict and pending musts", form(verdict="**Critic verdict / score:** pending", musts="**All MUSTs fixed:** pending"), "", ["Critic verdict/score does not pass (pending)", NOT_YES]),
        ("dependabot empty", "", "dependabot[bot]", []),
        ("dependabot preview", "", "dependabot-preview[bot]", []),
        ("human named dependabot-not", "", "dependabot-not-a-bot", ["missing Actor", "missing Critic", "missing Critic verdict/score", "missing All MUSTs fixed"]),
    ]
    failed = 0
    for name, body, author, want in cases:
        got = problems(body, author)
        if got != want:
            failed += 1
            print(f"self-test {name}: got {got}, want {want}", file=sys.stderr)
    if failed:
        print(f"self-test: {failed} case(s) failed", file=sys.stderr)
        return 1
    print(f"self-test: {len(cases)} cases hold")
    return 0


def main():
    if "--self-test" in sys.argv[1:]:
        return self_test()
    if "PR_BODY" in os.environ:
        body = os.environ["PR_BODY"]
    else:
        body = sys.stdin.read()
    author = os.environ.get("PR_AUTHOR", "")
    bad = problems(body, author)
    if dependabot(author):
        print("Dependabot PR — actor-critic field check skipped")
        return 0
    if bad:
        emit("Actor-critic fields: " + "; ".join(bad))
        return 1
    print("actor-critic fields pass; critic differs from actor; verdict may ship")
    return 0


if __name__ == "__main__":
    sys.exit(main())
