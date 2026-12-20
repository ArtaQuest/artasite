/**
 * Synchronous in-flight submission lock for composers and inline editors.
 *
 * React `busy` state updates asynchronously across renders, so a rapid double-click
 * or repeated Cmd/Ctrl+Enter can invoke a submit handler twice before the disabled
 * attribute commits. Holding this lock in a ref blocks re-entry synchronously on
 * the same tick.
 */
export interface SubmitGuard {
  /** Acquires the lock if idle; returns false if a submission is already in flight. */
  tryAcquire(): boolean;
  /** Releases the lock so subsequent submissions can proceed. */
  release(): void;
  /** True while a submission holds the lock. */
  isInFlight(): boolean;
  /** Runs an async task once while idle; returns null if already in flight. */
  run<T>(task: () => Promise<T>): Promise<T | null>;
}

export function createSubmitGuard(): SubmitGuard {
  let active = false;
  const tryAcquire = (): boolean => {
    if (active) return false;
    active = true;
    return true;
  };
  const release = (): void => {
    active = false;
  };
  const isInFlight = (): boolean => active;
  const run = async <T>(task: () => Promise<T>): Promise<T | null> => {
    if (!tryAcquire()) return null;
    try {
      return await task();
    } finally {
      release();
    }
  };
  return { tryAcquire, release, isInFlight, run };
}
