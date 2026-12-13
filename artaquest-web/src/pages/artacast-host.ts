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
