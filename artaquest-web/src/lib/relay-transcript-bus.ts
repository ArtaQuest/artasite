export type RelayTranscriptMsg = {
  t: "transcript";
  text: string;
  final: boolean;
  start_s?: number;
  end_s?: number;
  wpm?: number;
  wpm_avg?: number;
};

type RelayListener = (ev: RelayTranscriptMsg) => void;
const relayListeners = new Set<RelayListener>();

export function emitRelayTranscript(ev: RelayTranscriptMsg): void {
  for (const fn of relayListeners) fn(ev);
}

export function subscribeRelayTranscript(fn: RelayListener): () => void {
  relayListeners.add(fn);
  return () => {
    relayListeners.delete(fn);
  };
}
