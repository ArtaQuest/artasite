import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  canConfirmRequest,
  confirmBlockReason,
  confirmDialogCopy,
  hostRowActions,
  hostLayout,
  isLegacyRow,
  type HostRequestLike,
} from "./artacast-host.ts";

const completeAcademic: HostRequestLike = {
  format: "academic",
  confirmed: 0,
  complete: { a: true, b: true },
};

const incompleteAcademic: HostRequestLike = {
  format: "academic",
  confirmed: 0,
  complete: { a: false, b: true },
};

const legacyCouple: HostRequestLike = {
  format: "couple",
  confirmed: 0,
  complete: { a: true, b: true },
};

describe("ArtaCast host view decisions (ART-A1)", () => {
  it("identifies legacy rows", () => {
    assert.equal(isLegacyRow(completeAcademic), false);
    assert.equal(isLegacyRow(legacyCouple), true);
    assert.equal(isLegacyRow({ format: undefined, confirmed: 0, complete: { a: false, b: false } }), true);
    assert.equal(isLegacyRow(null), false);
  });

  it("gates Confirm on completeness and format", () => {
    assert.equal(confirmBlockReason(completeAcademic), "");
    assert.equal(canConfirmRequest(completeAcademic), true);

    assert.equal(confirmBlockReason(incompleteAcademic), "Waiting for the guest to finish their application");
    assert.equal(canConfirmRequest(incompleteAcademic), false);

    assert.ok(confirmBlockReason(legacyCouple).length > 0);
    assert.equal(canConfirmRequest(legacyCouple), false);

    assert.equal(canConfirmRequest({ ...completeAcademic, confirmed: 1700000000 }), false);
  });

  it("renders a single host layout even when the host has a legacy request of their own", () => {
    const hostWithLegacy = hostLayout({ is_host: true }, legacyCouple);
    assert.equal(hostWithLegacy.mode, "host");
    assert.equal(hostWithLegacy.showGuestHero, false);
    assert.equal(hostWithLegacy.showGuestChecklist, false);
    assert.equal(hostWithLegacy.showThumbnailRail, false);
    assert.equal(hostWithLegacy.showCollapsedOwnApplication, true);

    const hostNoReq = hostLayout({ is_host: true }, null);
    assert.equal(hostNoReq.mode, "host");
    assert.equal(hostNoReq.showCollapsedOwnApplication, false);
  });

  it("keeps non-host guest layout unchanged", () => {
    assert.deepEqual(hostLayout({ is_host: false }, null), {
      mode: "guest", showGuestHero: true, showGuestChecklist: false, showThumbnailRail: false, showCollapsedOwnApplication: false,
    });
    assert.deepEqual(hostLayout({ is_host: false }, completeAcademic), {
      mode: "guest", showGuestHero: true, showGuestChecklist: true, showThumbnailRail: false, showCollapsedOwnApplication: false,
    });
    assert.deepEqual(hostLayout({ is_host: false }, legacyCouple), {
      mode: "guest", showGuestHero: true, showGuestChecklist: true, showThumbnailRail: true, showCollapsedOwnApplication: false,
    });
  });

  it("computes host row actions for legacy, incomplete, complete, and confirmed rows", () => {
    assert.deepEqual(hostRowActions(legacyCouple), {
      showLegacyBadge: true,
      showArchive: true,
      showConfirm: false,
      confirmDisabled: true,
      confirmReason: "Legacy couples-format requests cannot be confirmed",
      showDecline: false,
      showConfirmedBadge: false,
    });
    assert.deepEqual(hostRowActions(incompleteAcademic), {
      showLegacyBadge: false,
      showArchive: false,
      showConfirm: true,
      confirmDisabled: true,
      confirmReason: "Waiting for the guest to finish their application",
      showDecline: true,
      showConfirmedBadge: false,
    });
    assert.deepEqual(hostRowActions(completeAcademic), {
      showLegacyBadge: false,
      showArchive: false,
      showConfirm: true,
      confirmDisabled: false,
      confirmReason: "",
      showDecline: true,
      showConfirmedBadge: false,
    });
    assert.equal(hostRowActions({ ...completeAcademic, confirmed: 1700000000 }).showConfirmedBadge, true);
  });

  it("builds ConfirmDialog copy for decline vs silent archive", () => {
    const decline = confirmDialogCopy("Ayse Yilmaz", false);
    assert.equal(decline.title, "Decline Ayse Yilmaz?");
    assert.equal(decline.confirmLabel, "Decline");
    assert.match(decline.body, /They are told/);

    const archive = confirmDialogCopy("Arash & Partner", true);
    assert.equal(archive.title, "Archive Arash & Partner?");
    assert.equal(archive.confirmLabel, "Archive");
    assert.match(archive.body, /silently without emailing/);
  });
});
