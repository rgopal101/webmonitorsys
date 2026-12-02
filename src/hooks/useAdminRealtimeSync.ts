import { useEffect } from "react";
import { useQueryClient, type QueryKey } from "@tanstack/react-query";

const TABLE_QUERY_KEYS: Record<string, QueryKey[]> = {
  profiles: [["profiles-count"], ["users-list"], ["report-profiles"], ["admin-subscriptions"]],
  user_roles: [["users-list"]],
  user_subscriptions: [["admin-subscriptions"], ["subscriptions-stats"], ["report-subscriptions"], ["users-list"]],
  websites: [["websites"], ["websites-stats"], ["websites-list-filter"], ["report-websites"], ["users-list"], ["user-domains"]],
  activity_logs: [["activity-logs"], ["recent-logs"], ["report-logs"]],
};

export function useAdminRealtimeSync() {
  const queryClient = useQueryClient();

  useEffect(() => {
    const invalidate = (keys: QueryKey[]) => {
      keys.forEach((queryKey) => {
        queryClient.invalidateQueries({ queryKey });
      });
    };

    const timer = window.setInterval(() => {
      Object.values(TABLE_QUERY_KEYS).forEach(invalidate);
    }, 10_000);

    return () => {
      window.clearInterval(timer);
    };
  }, [queryClient]);
}
