import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  inferCameraFacing,
  nextCameraFacing,
  physicalMicId,
  pickCameraForFacing,
  selectedMicValue,
} from "./device-select.ts";

describe("physicalMicId", () => {
  it("resolves an enhancer output track to its handle's physical source id", () => {
    const sourceTrack = { getSettings: () => ({ deviceId: "earpods-1" }) };
    const outputTrack = { getSettings: () => ({ deviceId: "synthetic-webaudio-dest" }) };
    const handles = new WeakMap<object, { sourceTrack: object }>([[outputTrack, { sourceTrack }]]);

    assert.equal(physicalMicId(outputTrack, (t) => handles.get(t)), "earpods-1");
  });

  it("never falls back to the enhancer output track id when the source track has no deviceId", () => {
    const sourceTrack = { getSettings: () => ({}) };
    const outputTrack = { getSettings: () => ({ deviceId: "synthetic-webaudio-dest" }) };
    const handles = new WeakMap<object, { sourceTrack: object }>([[outputTrack, { sourceTrack }]]);

    assert.equal(physicalMicId(outputTrack, (t) => handles.get(t)), "");
  });

  it("resolves a native track to its own deviceId when no handle is registered", () => {
    const nativeTrack = { getSettings: () => ({ deviceId: "builtin-mic" }) };

    assert.equal(physicalMicId(nativeTrack, () => undefined), "builtin-mic");
    assert.equal(physicalMicId(nativeTrack), "builtin-mic");
  });

  it("returns empty string for missing tracks or tracks without getSettings", () => {
    assert.equal(physicalMicId(null), "");
    assert.equal(physicalMicId(undefined), "");
    assert.equal(physicalMicId({}), "");
  });
});

describe("selectedMicValue", () => {
  const mics = [
    { deviceId: "artamic-virtual" },
    { deviceId: "builtin-mic" },
    { deviceId: "default" },
    { deviceId: "earpods-1" },
  ];

  it("prefers chosenId over liveId and prefId when listed", () => {
    assert.equal(
      selectedMicValue({
        chosenId: "earpods-1",
        liveId: "builtin-mic",
        prefId: "artamic-virtual",
        mics,
      }),
      "earpods-1",
    );
  });

  it("falls back to liveId then prefId when earlier ids are absent or unlisted", () => {
    assert.equal(
      selectedMicValue({ chosenId: "", liveId: "builtin-mic", prefId: "artamic-virtual", mics }),
      "builtin-mic",
    );
    assert.equal(
      selectedMicValue({ chosenId: "unplugged", liveId: "", prefId: "earpods-1", mics }),
      "earpods-1",
    );
  });

  it("returns empty string when chosen, live, and preferred ids are not in the device list", () => {
    assert.equal(
      selectedMicValue({
        chosenId: "removed-usb-mic",
        liveId: "removed-usb-mic",
        prefId: "old-pref",
        mics: [{ deviceId: "artamic-virtual" }, { deviceId: "builtin-mic" }],
      }),
      "",
    );
  });

  it("treats Chrome's 'default' pseudo-device as an ordinary listed id", () => {
    assert.equal(
      selectedMicValue({ chosenId: "default", liveId: "builtin-mic", prefId: "", mics }),
      "default",
    );
    assert.equal(
      selectedMicValue({
        chosenId: "default",
        liveId: "",
        prefId: "",
        mics: [{ deviceId: "builtin-mic" }],
      }),
      "",
    );
  });
});

describe("mobile camera facing helpers (#282)", () => {
  it("toggles camera facing mode between user and environment", () => {
    assert.equal(nextCameraFacing("user"), "environment");
    assert.equal(nextCameraFacing("environment"), "user");
  });

  it("infers facingMode from track settings and defaults to user", () => {
    assert.equal(inferCameraFacing({ getSettings: () => ({ facingMode: "environment" }) }), "environment");
    assert.equal(inferCameraFacing({ getSettings: () => ({ facingMode: "user" }) }), "user");
    assert.equal(inferCameraFacing({ getSettings: () => ({}) }), "user");
    assert.equal(inferCameraFacing(null), "user");
  });

  it("picks a camera matching target facingMode by label or falls back to the other camera", () => {
    const cams = [
      { deviceId: "cam-front", label: "Front Camera" },
      { deviceId: "cam-rear", label: "Back Triple Camera" },
    ];
    assert.equal(pickCameraForFacing(cams, "environment", "cam-front"), "cam-rear");
    assert.equal(pickCameraForFacing(cams, "user", "cam-rear"), "cam-front");

    // Unlabeled cameras (before permission or generic labels): fall back to other camera
    const unlabeled = [{ deviceId: "c1", label: "" }, { deviceId: "c2", label: "" }];
    assert.equal(pickCameraForFacing(unlabeled, "environment", "c1"), "c2");
    assert.equal(pickCameraForFacing([{ deviceId: "only", label: "Webcam" }], "environment", "only"), "");
  });
});
