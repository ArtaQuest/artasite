import { isLoggedIn } from "../lib/auth";
import { ReleaseUpload } from "../components/ReleaseUpload";
import { BackLink, PageHero, SignInGate } from "../components/ui";

export default function ReleaseUploadPage() {
  if (!isLoggedIn()) {
    return (
      <main className="mx-auto w-full max-w-3xl px-4 py-16">
        <SignInGate
          title="Release Upload"
          body="Sign in to upload a finished release and queue it for distribution."
        />
      </main>
    );
  }

  return (
    <main className="mx-auto flex w-full max-w-4xl flex-col gap-5 px-4 py-8">
      <BackLink href="/studio">Back to Studio</BackLink>
      <PageHero
        eyebrow="Studio"
        title="Release Upload"
        lede="Upload a finished audio/video release with cover art and notebook provenance, then distribute it with one click."
      />
      <ReleaseUpload />
    </main>
  );
}
