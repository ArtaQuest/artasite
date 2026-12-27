import { useEffect, useState } from "react";
import { getCreatorStatus, isLoggedIn, localePath, type CreatorStatus } from "../lib/wp";
import { NeonDevDashboard } from "../components/NeonDevDashboard";
import { Button, PageHero, SignInGate, SkeletonGrid } from "../components/ui";
import NotFound from "./NotFound";

/**
 * Admin-only Dev Dashboard (/studio/dev) for monitoring Neon A–F MCP activity
 * and token-per-hour production over time (issue #320, #352).
 */
export default function StudioDev() {
  const [status, setStatus] = useState<CreatorStatus | null | undefined>(undefined);

  useEffect(() => {
    if (isLoggedIn()) {
      getCreatorStatus().then(setStatus).catch(() => setStatus(null));
    }
  }, []);

  if (!isLoggedIn()) {
    return <SignInGate title="Dev Dashboard" body="Sign in with an administrator account to view Neon activity telemetry." />;
  }
  if (status === undefined) return <SkeletonGrid count={4} />;
  if (!status?.operator) return <NotFound />;

  return (
    <div className="flex flex-col gap-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <PageHero
          title="Dev Dashboard"
          lede="Monitor Neon A–F token production per hour, call throughput, error rates, and idle alerts."
        />
        <Button variant="outline" size="sm" href={localePath("/console/")}>
          ← Operator console
        </Button>
      </div>
      <NeonDevDashboard />
    </div>
  );
}
