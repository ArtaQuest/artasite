/**
 * Post-claim / post-Instagram-login onboarding card (#384):
 *  1. Required Date of Birth gate (before finalizing the claimed account)
 *     with an immediate KVKK "Delete my account & data" option right on the same screen.
 *  2. Imported Instagram connections & follow recommendations with one-tap Follow / Follow all / Skip.
 */
import { useEffect, useState, type FormEvent } from "react";
import { Avatar, Button, Card, ErrorNote, Input, StatusNote } from "./ui";
import { BlueCheck } from "./BlueCheck";
import {
  deleteClaimedAccount,
  getInstagramFollowRecommendations,
} from "../lib/auth";
import { VerifyApi } from "../lib/verify";
import { followUser, localePath } from "../lib/wp";
import { profileNameDir, resolveProfileName } from "../lib/profile-names";
import {
  buildProfilePath,
  canSubmitClaimDelete,
  validateClaimDob,
  type FollowRecommendation,
} from "../pages/profile-claim";

type ClaimOnboardingProps = {
  slug?: string;
  igHandle?: string | null;
  source?: "claim" | "login";
  onDone: () => void;
};

export function ClaimOnboarding({
  slug,
  igHandle,
  source = "claim",
  onDone,
}: ClaimOnboardingProps) {
  const [stage, setStage] = useState<"dob" | "recommendations" | "deleted">("dob");
  const [dob, setDob] = useState("");
  const [dobBusy, setDobBusy] = useState(false);
  const [dobError, setDobError] = useState("");

  // Immediate KVKK deletion dialog state (accessible right from the post-claim screen before the DOB gate).
  const [deleteOpen, setDeleteOpen] = useState(false);
  const [deleteConfirm, setDeleteConfirm] = useState("");
  const [deleteBusy, setDeleteBusy] = useState(false);
  const [deleteError, setDeleteError] = useState("");
  const [deleteRedirect, setDeleteRedirect] = useState("/");
  const [deleteArchived, setDeleteArchived] = useState(false);

  // Follow recommendations state.
  const [recs, setRecs] = useState<FollowRecommendation[]>([]);
  const [recsState, setRecsState] = useState<"idle" | "loading" | "ready">("idle");
  const [followedIds, setFollowedIds] = useState<Record<number, boolean>>({});
  const [busyIds, setBusyIds] = useState<Record<number, boolean>>({});
  const [followAllBusy, setFollowAllBusy] = useState(false);
  const [followError, setFollowError] = useState("");

  useEffect(() => {
    if (stage !== "recommendations") return;
    let live = true;
    setRecsState("loading");
    setFollowError("");
    getInstagramFollowRecommendations().then((items) => {
      if (!live) return;
      setRecs(items);
      const initial: Record<number, boolean> = {};
      for (const item of items) {
        if (item.isFollowing) initial[item.id] = true;
      }
      setFollowedIds(initial);
      setRecsState("ready");
    });
    return () => {
      live = false;
    };
  }, [stage]);

  async function submitDob(e: FormEvent) {
    e.preventDefault();
    if (dobBusy) return;
    const check = validateClaimDob(dob);
    if (!check.ok) {
      setDobError(check.message);
      return;
    }
    setDobBusy(true);
    setDobError("");
    try {
      const r = await VerifyApi.setIdentity("", check.value);
      if (r?.ok || r?.has_identity) {
        setStage("recommendations");
      } else {
        setDobError(r?.message || "Could not save your date of birth. Please try again.");
      }
    } catch {
      setDobError("Could not save your date of birth. Please try again.");
    } finally {
      setDobBusy(false);
    }
  }

  async function confirmDeleteAccount() {
    if (!canSubmitClaimDelete(deleteConfirm) || deleteBusy) return;
    setDeleteBusy(true);
    setDeleteError("");
    const r = await deleteClaimedAccount();
    if (r.ok) {
      setDeleteArchived(Boolean(r.archived));
      setDeleteRedirect(r.redirect || localePath("/"));
      setStage("deleted");
      setDeleteBusy(false);
      return;
    }
    setDeleteError(r.message || "Could not delete your account right now. Please try again.");
    setDeleteBusy(false);
  }

  async function toggleRecFollow(rec: FollowRecommendation) {
    if (busyIds[rec.id]) return;
    const next = !followedIds[rec.id];
    setBusyIds((prev) => ({ ...prev, [rec.id]: true }));
    setFollowedIds((prev) => ({ ...prev, [rec.id]: next }));
    setFollowError("");
    try {
      await followUser(rec.id, next);
    } catch {
      setFollowedIds((prev) => ({ ...prev, [rec.id]: !next }));
      setFollowError("Could not update follow status. Please try again.");
    } finally {
      setBusyIds((prev) => ({ ...prev, [rec.id]: false }));
    }
  }

  async function followAll() {
    if (followAllBusy) return;
    const pending = recs.filter((r) => !followedIds[r.id]);
    if (pending.length === 0) return;
    setFollowAllBusy(true);
    setFollowError("");
    let failed = 0;
    for (const rec of pending) {
      try {
        await followUser(rec.id, true);
        setFollowedIds((prev) => ({ ...prev, [rec.id]: true }));
      } catch {
        failed += 1;
      }
    }
    if (failed > 0) {
      setFollowError("Some accounts could not be followed right now. You can retry individually.");
    }
    setFollowAllBusy(false);
  }

  if (stage === "deleted") {
    return (
      <Card
        as="section"
        role="status"
        className="flex flex-col gap-3 border-line bg-space-2 p-5 text-start"
      >
        <h2 className="text-[18px] font-bold tracking-tight text-ink">
          Account permanently deleted
        </h2>
        <p className="text-[14px] leading-relaxed text-ink-2">
          Your ArtaQuest profile, photo, and imported Instagram data have been removed and you have been signed out.
          {deleteArchived
            ? " A compliance archive was recorded before live erasure."
            : ""}
        </p>
        <div className="mt-1 flex flex-wrap items-center gap-3">
          <Button
            type="button"
            onClick={() => window.location.assign(deleteRedirect)}
            className="h-10 px-5 text-[14px]"
          >
            Return to home
          </Button>
        </div>
      </Card>
    );
  }

  const displayHandle = igHandle || slug || "";
  const unfollowedCount = recs.filter((r) => !followedIds[r.id]).length;

  return (
    <Card
      as="section"
      aria-label={source === "claim" ? "Finish claiming your profile" : "Instagram onboarding"}
      className="flex flex-col gap-4 border-yang/40 bg-space-2 p-5 text-start"
    >
      {stage === "dob" ? (
        <>
          <div>
            <h2 className="text-[18px] font-bold tracking-tight text-ink">
              {source === "claim" ? "Finish claiming your profile" : "Complete your ArtaQuest profile"}
            </h2>
            <p className="mt-1 text-[13.5px] leading-relaxed text-ink-2">
              {displayHandle ? (
                <>
                  Instagram verified <strong className="text-ink" data-ay-skip="1">@{displayHandle}</strong>. Enter your date of birth to finalize your account.
                </>
              ) : (
                "Instagram verified your account. Enter your date of birth to finish setup."
              )}
            </p>
          </div>

          <form onSubmit={submitDob} className="flex flex-col gap-3 sm:max-w-sm">
            <label className="flex flex-col gap-1 text-[13px] font-medium text-ink-2">
              Date of birth
              <Input
                type="date"
                value={dob}
                onChange={(e) => {
                  setDob(e.target.value);
                  if (dobError) setDobError("");
                }}
                required
                aria-label="Date of birth"
                className="bg-space-1"
              />
            </label>
            <p className="text-[12px] text-ink-3">
              Every ArtaQuest account requires a date of birth.
            </p>
            {dobError && <ErrorNote>{dobError}</ErrorNote>}
            <div className="flex flex-wrap items-center gap-2.5 pt-1">
              <Button type="submit" disabled={dobBusy || !dob} className="h-10 px-5 text-[14px]">
                {dobBusy ? "Saving…" : "Save and continue"}
              </Button>
              {!deleteOpen && (
                <Button
                  type="button"
                  variant="outline"
                  onClick={() => {
                    setDeleteOpen(true);
                    setDeleteError("");
                  }}
                  className="h-10 border-rose-400/40 px-4 text-[13.5px] text-rose-300 hover:border-rose-300 hover:text-rose-200"
                >
                  Delete my account &amp; data
                </Button>
              )}
            </div>
          </form>
        </>
      ) : (
        <>
          <div className="flex flex-wrap items-start justify-between gap-3">
            <div>
              <h2 className="text-[18px] font-bold tracking-tight text-ink">
                People you may know from Instagram
              </h2>
              <p className="mt-1 text-[13.5px] leading-relaxed text-ink-2">
                Follow imported Instagram connections already on ArtaQuest and recommended creators.
              </p>
            </div>
            <div className="flex flex-wrap items-center gap-2">
              {recsState === "ready" && unfollowedCount > 0 && (
                <Button
                  type="button"
                  onClick={() => void followAll()}
                  disabled={followAllBusy}
                  className="h-9 px-4 text-[13px]"
                >
                  {followAllBusy ? "Following…" : `Follow all (${unfollowedCount})`}
                </Button>
              )}
              <Button
                type="button"
                variant="outline"
                onClick={onDone}
                className="h-9 px-4 text-[13px]"
              >
                {recs.length > 0 ? "Continue" : "Skip"}
              </Button>
            </div>
          </div>

          {recsState === "loading" && (
            <StatusNote className="py-4">Loading recommendations…</StatusNote>
          )}
          {followError && <ErrorNote>{followError}</ErrorNote>}

          {recsState === "ready" && recs.length === 0 && (
            <StatusNote className="py-3">
              No Instagram connections matched yet. You can explore ArtaQuest and follow people anytime.
            </StatusNote>
          )}

          {recsState === "ready" && recs.length > 0 && (
            <ul className="grid list-none grid-cols-1 gap-2.5 sm:grid-cols-2">
              {recs.map((rec) => {
                const displayName = resolveProfileName(rec);
                const dir = profileNameDir(rec);
                const isFollowed = Boolean(followedIds[rec.id]);
                return (
                  <li
                    key={rec.id}
                    className="flex items-center justify-between gap-3 rounded-card border border-line bg-space-1 p-3"
                  >
                    <a
                      href={localePath(buildProfilePath(rec.slug))}
                      className="flex min-w-0 flex-1 items-center gap-3 text-start hover:opacity-90"
                    >
                      <span data-ay-skip="1" className="inline-flex shrink-0">
                        <Avatar src={rec.avatar} name={displayName} className="h-10 w-10 text-[14px]" />
                      </span>
                      <span className="min-w-0 flex-1">
                        <span
                          data-ay-skip="1"
                          dir={dir}
                          className="block truncate text-[14px] font-semibold text-ink"
                        >
                          {displayName}
                          {rec.verified && <BlueCheck size={14} className="ms-1" />}
                        </span>
                        <span className="block truncate text-[12px] text-ink-3" data-ay-skip="1">
                          @{rec.slug}
                        </span>
                        {rec.reason && (
                          <span className="block truncate text-[11.5px] text-ink-3">
                            {rec.reason}
                          </span>
                        )}
                      </span>
                    </a>
                    <Button
                      type="button"
                      size="sm"
                      variant={isFollowed ? "outline" : "primaryYin"}
                      disabled={Boolean(busyIds[rec.id]) || followAllBusy}
                      onClick={() => void toggleRecFollow(rec)}
                      className="h-8 shrink-0 px-3.5 text-[12.5px]"
                    >
                      {isFollowed ? "Following" : "Follow"}
                    </Button>
                  </li>
                );
              })}
            </ul>
          )}

          <div className="flex flex-wrap items-center justify-between gap-3 border-t border-line pt-3">
            {!deleteOpen ? (
              <button
                type="button"
                onClick={() => {
                  setDeleteOpen(true);
                  setDeleteError("");
                }}
                className="text-[12.5px] font-semibold text-rose-300 transition-colors hover:text-rose-200"
              >
                Delete my account &amp; data
              </button>
            ) : (
              <span />
            )}
            <Button type="button" onClick={onDone} className="h-9 px-5 text-[13.5px]">
              Done
            </Button>
          </div>
        </>
      )}

      {deleteOpen && (
        <div
          role="dialog"
          aria-label="Delete my account and data"
          className="flex flex-col gap-3 rounded-card border border-rose-400/35 bg-space-1 p-4 text-start"
        >
          <h3 className="text-[15px] font-bold text-rose-300">
            Delete my account &amp; data
          </h3>
          <p className="text-[13px] leading-relaxed text-ink-2">
            This permanently erases your ArtaQuest profile, profile photo, and imported Instagram data from the live site and signs you out immediately. Under KVKK compliance, a deletion record is archived before live purge. This cannot be undone.
          </p>
          <label className="flex flex-col gap-1 text-[12.5px] font-medium text-ink-2 sm:max-w-xs">
            Type DELETE to confirm
            <Input
              value={deleteConfirm}
              onChange={(e) => setDeleteConfirm(e.target.value)}
              autoCapitalize="characters"
              autoCorrect="off"
              spellCheck={false}
              placeholder="DELETE"
              aria-label="Type DELETE to confirm account deletion"
              className="bg-space-2"
            />
          </label>
          {deleteError && <ErrorNote>{deleteError}</ErrorNote>}
          <div className="flex flex-wrap items-center gap-2.5">
            <Button
              type="button"
              onClick={() => void confirmDeleteAccount()}
              disabled={deleteBusy || !canSubmitClaimDelete(deleteConfirm)}
              className="h-9 border border-rose-400/40 bg-rose-500/20 px-4 text-[13px] font-semibold text-rose-200 hover:bg-rose-500/30 disabled:opacity-40"
            >
              {deleteBusy ? "Deleting…" : "Permanently delete my account"}
            </Button>
            <Button
              type="button"
              variant="ghost"
              disabled={deleteBusy}
              onClick={() => {
                setDeleteOpen(false);
                setDeleteConfirm("");
                setDeleteError("");
              }}
              className="h-9 px-3.5 text-[13px]"
            >
              Cancel
            </Button>
          </div>
        </div>
      )}
    </Card>
  );
}
