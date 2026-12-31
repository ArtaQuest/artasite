// Modal dialog keyboard & focus management helper for PlayerBar ("Now playing" sheet)
// and VideoLightbox (#594). Kept pure/DOM-decoupled where possible so Node unit tests
// can exercise Escape dismissal and Tab/Shift+Tab focus-trap semantics directly.

export const DIALOG_FOCUSABLE_SELECTOR =
  'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), video[controls], audio[controls], [tabindex]:not([tabindex="-1"])';

export type FocusableLike = {
  focus: () => void;
};

export type DialogContainerLike<A = unknown> = {
  contains: (node: A) => boolean;
  focus?: () => void;
};

export type DialogKeyEventLike = {
  key: string;
  shiftKey: boolean;
  defaultPrevented?: boolean;
  preventDefault: () => void;
  stopPropagation?: () => void;
};

export function getFocusableElements(container: HTMLElement): HTMLElement[] {
  return Array.from(container.querySelectorAll<HTMLElement>(DIALOG_FOCUSABLE_SELECTOR)).filter((el) => {
    if (el.hasAttribute("hidden") || el.getAttribute("aria-hidden") === "true") return false;
    if (typeof window !== "undefined" && typeof window.getComputedStyle === "function") {
      const style = window.getComputedStyle(el);
      if (style.display === "none" || style.visibility === "hidden") return false;
    }
    return el.getClientRects().length > 0 || el.offsetParent !== null;
  });
}

/**
 * Pure keyboard handler for modal dialogs:
 * - Escape closes the dialog (preventDefault + stopPropagation + onClose).
 * - Tab / Shift+Tab traps focus within the dialog's focusable descendants (or container fallback).
 * Returns true if the event was handled.
 */
export function handleModalDialogKeyDown<T extends FocusableLike, A = unknown>(
  e: DialogKeyEventLike,
  opts: {
    container: DialogContainerLike<A>;
    getFocusables: () => readonly T[];
    activeElement: A;
    onClose: () => void;
  },
): boolean {
  if (e.defaultPrevented) return false;

  if (e.key === "Escape") {
    e.preventDefault();
    e.stopPropagation?.();
    opts.onClose();
    return true;
  }

  if (e.key !== "Tab") return false;

  const focusables = opts.getFocusables();
  if (!focusables.length) {
    e.preventDefault();
    opts.container.focus?.();
    return true;
  }

  const first = focusables[0];
  const last = focusables[focusables.length - 1];
  const inside = opts.container.contains(opts.activeElement);
  const active: unknown = opts.activeElement;

  if (e.shiftKey) {
    if (active === first || !inside) {
      e.preventDefault();
      last.focus();
      return true;
    }
  } else if (active === last || !inside) {
    e.preventDefault();
    first.focus();
    return true;
  }

  return false;
}

/**
 * Attaches WAI-ARIA modal dialog behavior to a mounted dialog container:
 * - Captures the focus restoration target (explicit trigger or document.activeElement)
 * - Moves focus into the first focusable descendant (or container fallback)
 * - Locks body scroll while open
 * - Handles Escape dismissal and Tab/Shift+Tab focus trapping
 * - Restores body scroll and focus on cleanup
 */
export function attachModalDialogBehavior(
  container: HTMLElement,
  opts: {
    onClose: () => void;
    restoreFocusTo?: HTMLElement | null;
  },
): () => void {
  const restoreTarget =
    opts.restoreFocusTo ??
    (document.activeElement instanceof HTMLElement ? document.activeElement : null);

  const initial = getFocusableElements(container)[0] ?? container;
  initial.focus();

  const prevOverflow = document.body.style.overflow;
  document.body.style.overflow = "hidden";

  const onKey = (e: KeyboardEvent) => {
    handleModalDialogKeyDown(e, {
      container,
      getFocusables: () => getFocusableElements(container),
      activeElement: document.activeElement,
      onClose: opts.onClose,
    });
  };
  document.addEventListener("keydown", onKey);

  return () => {
    document.removeEventListener("keydown", onKey);
    document.body.style.overflow = prevOverflow;
    if (restoreTarget?.isConnected) {
      restoreTarget.focus();
    }
  };
}
