export type AppUser = {
  id: string;
  email?: string;
  user_metadata?: { full_name?: string };
};

export type AppSession = { user: AppUser };
type ApiError = Error | null;
type ApiResult<T> = { data: T | null; error: ApiError };

const API_BASE = (import.meta.env.VITE_API_BASE_URL || "/api").replace(/\/$/, "");
let csrfToken = "";
const authListeners = new Set<(event: string, session: AppSession | null) => void>();

async function fetchBody(path: string, init: RequestInit = {}, needsCsrf = false): Promise<any> {
  if (needsCsrf && !csrfToken) {
    const sessionResponse = await fetch(`${API_BASE}/auth/session`, { credentials: "include" });
    const sessionPayload = await sessionResponse.json().catch(() => ({}));
    csrfToken = sessionPayload.csrf_token || "";
    if (!sessionResponse.ok) throw new Error(sessionPayload?.error?.message || "Could not start a secure session.");
  }
  const headers = new Headers(init.headers);
  if (needsCsrf && csrfToken) headers.set("X-CSRF-Token", csrfToken);
  if (init.body && !(init.body instanceof FormData) && !headers.has("Content-Type")) {
    headers.set("Content-Type", "application/json");
  }
  const response = await fetch(`${API_BASE}${path}`, { ...init, headers, credentials: "include" });
  const payload = await response.json().catch(() => ({}));
  const refreshedCsrfToken = payload?.csrf_token ?? payload?.data?.csrf_token;
  if (refreshedCsrfToken) csrfToken = refreshedCsrfToken;
  if (!response.ok) throw new Error(payload?.error?.message || `Request failed (${response.status}).`);
  return payload;
}

function resultError(error: unknown): Error {
  return error instanceof Error ? error : new Error("Request failed.");
}

class DataQuery implements PromiseLike<ApiResult<any>> {
  private method: "GET" | "POST" | "PATCH" | "DELETE" = "GET";
  private values: any = null;
  private selection = "*";
  private readonly filters: Array<[string, string, string]> = [];
  private readonly ordering: string[] = [];
  private rowLimit: number | null = null;
  private cardinality: "many" | "single" | "maybeSingle" = "many";

  constructor(private readonly table: string) {}

  select(columns = "*"): this {
    this.selection = columns;
    return this;
  }

  insert(values: any): this {
    this.method = "POST";
    this.values = values;
    return this;
  }

  update(values: any): this {
    this.method = "PATCH";
    this.values = values;
    return this;
  }

  delete(): this {
    this.method = "DELETE";
    return this;
  }

  eq(field: string, value: unknown): this {
    this.filters.push([field, "eq", String(value)]);
    return this;
  }

  gte(field: string, value: unknown): this {
    this.filters.push([field, "gte", String(value)]);
    return this;
  }

  lte(field: string, value: unknown): this {
    this.filters.push([field, "lte", String(value)]);
    return this;
  }

  in(field: string, values: unknown[]): this {
    this.filters.push([field, "in", JSON.stringify(values)]);
    return this;
  }

  not(field: string, operator: string, value: unknown): this {
    if (operator === "is" && value === null) this.filters.push([field, "ne", "null"]);
    return this;
  }

  order(field: string, options: { ascending?: boolean } = {}): this {
    this.ordering.push(`${field}.${options.ascending === false ? "desc" : "asc"}`);
    return this;
  }

  limit(count: number): this {
    this.rowLimit = count;
    return this;
  }

  single(): this {
    this.cardinality = "single";
    return this;
  }

  maybeSingle(): this {
    this.cardinality = "maybeSingle";
    return this;
  }

  private async execute(): Promise<ApiResult<any>> {
    const query = new URLSearchParams();
    query.set("select", this.selection);
    for (const [field, operator, value] of this.filters) query.set(`filter[${field}][${operator}]`, value);
    if (this.ordering.length) query.set("order", this.ordering.join(","));
    if (this.rowLimit !== null) query.set("limit", String(this.rowLimit));
    const encodedQuery = query.toString();
    const path = `/data/${encodeURIComponent(this.table)}${encodedQuery ? `?${encodedQuery}` : ""}`;
    try {
      const payload = await fetchBody(path, {
        method: this.method,
        ...(this.values === null ? {} : { body: JSON.stringify(this.values) }),
      }, this.method !== "GET");
      let data = payload.data;
      if (this.cardinality !== "many") {
        const rows = Array.isArray(data) ? data : data == null ? [] : [data];
        if (this.cardinality === "single" && rows.length !== 1) {
          return { data: null, error: new Error(rows.length === 0 ? "No record found." : "More than one record was returned.") };
        }
        data = rows[0] ?? null;
      }
      return { data: data ?? null, error: null };
    } catch (error) {
      return { data: null, error: resultError(error) };
    }
  }

  then<TResult1 = ApiResult<any>, TResult2 = never>(
    onfulfilled?: ((value: ApiResult<any>) => TResult1 | PromiseLike<TResult1>) | null,
    onrejected?: ((reason: any) => TResult2 | PromiseLike<TResult2>) | null,
  ): Promise<TResult1 | TResult2> {
    return this.execute().then(onfulfilled ?? undefined, onrejected ?? undefined);
  }
}

async function authRequest(path: string, body?: unknown): Promise<any> {
  return fetchBody(path, {
    method: body === undefined ? "GET" : "POST",
    ...(body === undefined ? {} : { body: JSON.stringify(body) }),
  }, body !== undefined);
}

function notifyAuth(event: string, session: AppSession | null): void {
  authListeners.forEach((listener) => listener(event, session));
}

export const api = {
  from(table: string) {
    return new DataQuery(table);
  },
  functions: {
    async invoke(name: string, options: { body?: unknown } = {}): Promise<ApiResult<any>> {
      try {
        const payload = await fetchBody(`/functions/${encodeURIComponent(name)}`, {
          method: "POST",
          body: JSON.stringify(options.body ?? {}),
        }, true);
        return { data: payload.data ?? null, error: null };
      } catch (error) {
        return { data: null, error: resultError(error) };
      }
    },
  },
  auth: {
    async getSession(): Promise<{ data: { session: AppSession | null }; error: ApiError }> {
      try {
        const payload = await authRequest("/auth/session");
        csrfToken = payload.csrf_token || csrfToken;
        return { data: { session: payload.session ?? null }, error: null };
      } catch (error) {
        return { data: { session: null }, error: resultError(error) };
      }
    },
    async getUser(): Promise<{ data: { user: AppUser | null }; error: ApiError }> {
      const { data } = await this.getSession();
      return { data: { user: data.session?.user ?? null }, error: null };
    },
    onAuthStateChange(callback: (event: string, session: AppSession | null) => void) {
      authListeners.add(callback);
      void this.getSession().then(({ data }) => callback("INITIAL_SESSION", data.session));
      return { data: { subscription: { unsubscribe: () => { authListeners.delete(callback); } } } };
    },
    async signInWithPassword(credentials: { email: string; password: string }): Promise<ApiResult<{ user: AppUser; session: AppSession }>> {
      try {
        const payload = await authRequest("/auth/login", credentials);
        const session = payload.data.session as AppSession;
        notifyAuth("SIGNED_IN", session);
        return { data: { user: payload.data.user, session }, error: null };
      } catch (error) {
        return { data: null, error: resultError(error) };
      }
    },
    async signUp(input: { email: string; password: string; options?: { data?: Record<string, unknown> } }): Promise<ApiResult<{ user: AppUser; session: null }>> {
      try {
        const payload = await authRequest("/auth/signup", input);
        return { data: { user: payload.data.user, session: null }, error: null };
      } catch (error) {
        return { data: null, error: resultError(error) };
      }
    },
    async signOut(): Promise<{ error: ApiError }> {
      try {
        await authRequest("/auth/logout", {});
        csrfToken = "";
        notifyAuth("SIGNED_OUT", null);
        return { error: null };
      } catch (error) {
        return { error: resultError(error) };
      }
    },
    async updateUser(attributes: { password: string }): Promise<{ error: ApiError }> {
      const resetToken = new URLSearchParams(window.location.search).get("token");
      try {
        await authRequest(resetToken ? "/auth/reset-password" : "/auth/change-password", resetToken
          ? { token: resetToken, password: attributes.password }
          : { password: attributes.password });
        return { error: null };
      } catch (error) {
        return { error: resultError(error) };
      }
    },
    async resetPasswordForEmail(email: string): Promise<{ error: ApiError }> {
      try {
        await authRequest("/auth/forgot-password", { email });
        return { error: null };
      } catch (error) {
        return { error: resultError(error) };
      }
    },
  },
  storage: {
    from(_bucket: string) {
      return {
        async upload(_path: string, file: File): Promise<ApiResult<{ path: string }>> {
          try {
            const form = new FormData();
            form.append("file", file);
            const payload = await fetchBody("/uploads", { method: "POST", body: form }, true);
            return { data: payload.data, error: null };
          } catch (error) {
            return { data: null, error: resultError(error) };
          }
        },
        getPublicUrl(path: string) {
          return { data: { publicUrl: `${API_BASE}/uploads/${encodeURIComponent(path)}` } };
        },
      };
    },
  },
};