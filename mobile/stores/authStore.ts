import AsyncStorage from '@react-native-async-storage/async-storage';
import * as SecureStore from 'expo-secure-store';
import { Platform } from 'react-native';
import { create } from 'zustand';
import { createJSONStorage, persist, type StateStorage } from 'zustand/middleware';

import type { Role, User } from '@/types/api';

interface AuthState {
  token: string | null;
  user: User | null;
  /**
   * Admin-panel tab keys the backend says this user may reach, from the
   * me/login payload — drives sidebar filtering identically to the web
   * (see AppLayout's showTab). Null when the backend didn't send it (older
   * server): callers fall back to showing everything.
   */
  accessibleTabs: string[] | null;
  activeLineId: number | null;
  /** Operator's selected workstation on the active line, used for step routing. */
  activeWorkstationId: number | null;
  hydrated: boolean;
  setSession: (payload: { token: string; user: User }) => void;
  setUser: (user: User) => void;
  setActiveLineId: (id: number | null) => void;
  setActiveWorkstationId: (id: number | null) => void;
  clear: () => void;
  setHydrated: () => void;
}

const TOKEN_KEY = 'openmes.auth.token';
const PROFILE_KEY = 'openmes.auth.profile';

async function readSecretToken(): Promise<string | null> {
  if (Platform.OS === 'web') return AsyncStorage.getItem(TOKEN_KEY);
  return SecureStore.getItemAsync(TOKEN_KEY);
}

async function writeSecretToken(token: string | null): Promise<void> {
  if (token) {
    if (Platform.OS === 'web') {
      await AsyncStorage.setItem(TOKEN_KEY, token);
    } else {
      await SecureStore.setItemAsync(TOKEN_KEY, token);
    }
    return;
  }
  if (Platform.OS === 'web') {
    await AsyncStorage.removeItem(TOKEN_KEY);
  } else {
    await SecureStore.deleteItemAsync(TOKEN_KEY);
  }
}

/**
 * Split persistence: only the bearer token stays in SecureStore (avoiding
 * Android's ~2048-byte SecureStore limit), while the user profile and active
 * line/workstation selections live in AsyncStorage.
 */
const splitAuthStorage: StateStorage = {
  getItem: async () => {
    const [rawProfile, rawToken] = await Promise.all([
      AsyncStorage.getItem(PROFILE_KEY),
      readSecretToken(),
    ]);

    // Migrate legacy single-blob SecureStore payloads seamlessly.
    if (!rawProfile && rawToken && rawToken.trimStart().startsWith('{')) {
      try {
        const legacy = JSON.parse(rawToken);
        const legacyState = legacy?.state ?? {};
        const migratedToken = typeof legacyState.token === 'string' ? legacyState.token : null;
        await Promise.all([
          AsyncStorage.setItem(
            PROFILE_KEY,
            JSON.stringify({
              ...legacy,
              state: { ...legacyState, token: undefined },
            }),
          ),
          writeSecretToken(migratedToken),
        ]);
        return JSON.stringify({
          ...legacy,
          state: { ...legacyState, token: migratedToken },
        });
      } catch {
        return null;
      }
    }

    if (!rawProfile && !rawToken) return null;

    let parsedProfile: { state?: Record<string, unknown>; version?: number } = {};
    if (rawProfile) {
      try {
        parsedProfile = JSON.parse(rawProfile) ?? {};
      } catch {
        parsedProfile = {};
      }
    }

    return JSON.stringify({
      version: parsedProfile.version ?? 0,
      state: {
        ...(parsedProfile.state ?? {}),
        token: rawToken ?? null,
      },
    });
  },
  setItem: async (_name, value) => {
    const parsed = JSON.parse(value) as { state?: Record<string, unknown>; version?: number };
    const state = { ...(parsed.state ?? {}) };
    const token = typeof state.token === 'string' ? state.token : null;
    delete state.token;

    await Promise.all([
      AsyncStorage.setItem(PROFILE_KEY, JSON.stringify({ ...parsed, state })),
      writeSecretToken(token),
    ]);
  },
  removeItem: async () => {
    await Promise.all([
      AsyncStorage.removeItem(PROFILE_KEY),
      writeSecretToken(null),
    ]);
  },
};

export const useAuthStore = create<AuthState>()(
  persist(
    (set) => ({
      token: null,
      user: null,
      accessibleTabs: null,
      activeLineId: null,
      activeWorkstationId: null,
      hydrated: false,
      setSession: ({ token, user }) =>
        set((s) => ({
          token,
          user,
          accessibleTabs: user.accessible_tabs ?? null,
          activeLineId: pickDefaultLine(user, s.activeLineId),
        })),
      setUser: (user) =>
        set((s) => ({
          user,
          accessibleTabs: user.accessible_tabs ?? null,
          activeLineId: pickDefaultLine(user, s.activeLineId),
        })),
      setActiveLineId: (id) =>
        // Clear the workstation when switching lines so we don't carry a stale ID.
        set({ activeLineId: id, activeWorkstationId: null }),
      setActiveWorkstationId: (id) => set({ activeWorkstationId: id }),
      clear: () =>
        set({ token: null, user: null, accessibleTabs: null, activeLineId: null, activeWorkstationId: null }),
      setHydrated: () => set({ hydrated: true }),
    }),
    {
      name: TOKEN_KEY,
      storage: createJSONStorage(() => splitAuthStorage),
      partialize: (state) => ({
        token: state.token,
        user: state.user,
        accessibleTabs: state.accessibleTabs,
        activeLineId: state.activeLineId,
        activeWorkstationId: state.activeWorkstationId,
      }),
      onRehydrateStorage: () => (state) => {
        state?.setHydrated();
      },
    },
  ),
);

function pickDefaultLine(user: User | null, current: number | null): number | null {
  if (!user) return null;
  const lines = user.lines ?? [];
  if (current && lines.some((l) => l.id === current)) return current;
  if (lines.length === 1) return lines[0].id;
  return current;
}

export function getRole(user: User | null | undefined): Role | null {
  if (!user) return null;
  if (user.role) return user.role as Role;
  const first = user.roles?.[0]?.name;
  return (first as Role) ?? null;
}

export function isSupervisorOrAdmin(user: User | null | undefined): boolean {
  const role = getRole(user);
  return role === 'Admin' || role === 'Supervisor';
}
