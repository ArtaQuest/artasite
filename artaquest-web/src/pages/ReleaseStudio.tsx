/**
 * Dedicated Studio Release Upload page (/studio/release, #417).
 *
 * Gives signed-in creators a direct URL to upload a finished music/video release,
 * jump to `/listen/{id}/`, and trigger one-click distribution.
 */
import { isLoggedIn } from "../lib/wp";
import { BackLink, PageHero, SignInGate } from "../components/ui";
import { ReleaseUpload } from "../components/ReleaseUpload";

export default function ReleaseStudio() {
  if (!isLoggedIn()) {
    return (
      <main className="mx-auto w-full max-w-3xl px-4 py-16">
        <SignInGate
          title="Upload a release"
          body="Sign in to upload a finished audio/video release and distribute it across ArtaQuest channels."
        />
      </main>
    );
  }

  return (
    <main className="mx-auto flex w-full max-w-3xl flex-col gap-5 px-4 py-8">
      <BackLink href="/studio">Back to Studio</BackLink>
      <PageHero
        eyebrow="Studio · Release"
        title="Release Upload"
        lede="Upload a finished track, optional lyric video, cover art, and reproducibility notebook, then distribute with one click."
      />
      <ReleaseUpload />
    </main>
  );
}
