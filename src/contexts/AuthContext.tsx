import { createContext, useContext, useEffect, useState, ReactNode } from "react";
import type { AppSession, AppUser } from "@/lib/apiClient";
import { api } from "@/lib/apiClient";
import { useNavigate } from "react-router-dom";

type AuthContextType = {
  session: AppSession | null;
  user: AppUser | null;
  userRole: string | null;
  userName: string | null;
  loading: boolean;
  signIn: (email: string, password: string) => Promise<{ error: Error | null }>;
  signOut: () => Promise<void>;
};

const AuthContext = createContext<AuthContextType | undefined>(undefined);

export function AuthProvider({ children }: { children: ReactNode }) {
  const [session, setSession] = useState<AppSession | null>(null);
  const [user, setUser] = useState<AppUser | null>(null);
  const [userRole, setUserRole] = useState<string | null>(null);
  const [userName, setUserName] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);

  const fetchRole = async (userId: string) => {
    const { data } = await api
      .from("user_roles")
      .select("role")
      .eq("user_id", userId)
      .maybeSingle();
    setUserRole(data?.role ?? null);
  };

  const fetchProfile = async (userId: string) => {
    const { data } = await api
      .from("profiles")
      .select("full_name")
      .eq("user_id", userId)
      .maybeSingle();
    setUserName(data?.full_name || null);
  };

  useEffect(() => {
    const { data: { subscription } } = api.auth.onAuthStateChange((_event, session) => {
      setSession(session);
      setUser(session?.user ?? null);
      if (session?.user) {
        setTimeout(() => fetchRole(session.user.id), 0);
        setTimeout(() => fetchProfile(session.user.id), 0);
      } else {
        setUserRole(null);
        setUserName(null);
      }
      setLoading(false);
    });

    api.auth.getSession().then(({ data: { session } }) => {
      setSession(session);
      setUser(session?.user ?? null);
      if (session?.user) {
        fetchRole(session.user.id);
        fetchProfile(session.user.id);
      }
      setLoading(false);
    });

    return () => subscription.unsubscribe();
  }, []);

  const signIn = async (email: string, password: string) => {
    const { error } = await api.auth.signInWithPassword({ email, password });
    return { error: error as Error | null };
  };

  const signOut = async () => {
    await api.auth.signOut();
  };

  return (
    <AuthContext.Provider value={{ session, user, userRole, userName, loading, signIn, signOut }}>
      {children}
    </AuthContext.Provider>
  );
}

export function useAuth() {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error("useAuth must be used within AuthProvider");
  return ctx;
}
