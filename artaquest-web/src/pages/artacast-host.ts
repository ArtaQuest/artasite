export type HostRequestLike = {
  format?: "academic" | "couple" | string;
  confirmed: number;
  complete: { a: boolean; b: boolean };
};

export type HostPageLike = {
  is_host: boolean;
};

export type HostLayoutDecision = {
  mode: "host" | "guest";
  showGuestHero: boolean;
  showGuestChecklist: boolean;
  showThumbnailRail: boolean;
  showCollapsedOwnApplication: boolean;
};

/** Legacy (couples-era) row: anything other than the current academic format. */
export function isLegacyRow(r: HostRequestLike | null | undefined): boolean {
  return !!r && r.format !== "academic";
}

/**
 * Returns "" when Confirm is allowed, otherwise a user-facing reason explaining
 * why Confirm is blocked.
 */
export function confirmBlockReason(r: HostRequestLike): string {
  if (isLegacyRow(r)) {
    return "Legacy couples-format requests cannot be confirmed";
  }
  if (!(r.complete.a && r.complete.b)) {
    return "Waiting for the guest to finish their application";
  }
  return "";
}

export function canConfirmRequest(r: HostRequestLike): boolean {
  return !r.confirmed && confirmBlockReason(r) === "";
}

export function hostLayout(page: HostPageLike, request: HostRequestLike | null | undefined): HostLayoutDecision {
  if (page.is_host) {
    return {
      mode: "host",
      showGuestHero: false,
      showGuestChecklist: false,
      showThumbnailRail: false,
      showCollapsedOwnApplication: !!request,
    };
  }
  return {
    mode: "guest",
    showGuestHero: true,
    showGuestChecklist: !!request,
    showThumbnailRail: !!request && isLegacyRow(request),
    showCollapsedOwnApplication: false,
  };
}

export type HostRowActions = {
  showLegacyBadge: boolean;
  showArchive: boolean;
  showConfirm: boolean;
  confirmDisabled: boolean;
  confirmReason: string;
  showDecline: boolean;
  showConfirmedBadge: boolean;
};

export function hostRowActions(r: HostRequestLike): HostRowActions {
  const legacy = isLegacyRow(r);
  const reason = confirmBlockReason(r);
  if (legacy) {
    return {
      showLegacyBadge: true,
      showArchive: true,
      showConfirm: false,
      confirmDisabled: true,
      confirmReason: reason,
      showDecline: false,
      showConfirmedBadge: false,
    };
  }
  return {
    showLegacyBadge: false,
    showArchive: false,
    showConfirm: !r.confirmed,
    confirmDisabled: !!reason,
    confirmReason: reason,
    showDecline: !r.confirmed,
    showConfirmedBadge: !!r.confirmed,
  };
}

export function confirmDialogCopy(label: string, silent: boolean): { title: string; body: string; confirmLabel: string } {
  return silent
    ? { title: `Archive ${label}?`, body: "This closes the legacy couples-format request silently without emailing the guests. Any booked meeting is cancelled.", confirmLabel: "Archive" }
    : { title: `Decline ${label}?`, body: "They are told, and the request closes.", confirmLabel: "Decline" };
}
