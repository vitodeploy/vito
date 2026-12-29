import { create } from 'zustand';
import { Configs } from '@/types';

const STORAGE_KEY = 'vito.bootstrap';

type BootstrapStatus = 'idle' | 'loading' | 'ready' | 'error';

type BootstrapState = {
  version: string | null;
  configs: Configs | null;
  publicKeyText: string;
  status: BootstrapStatus;
  hydrateFromCache: () => void;
  fetch: () => Promise<void>;
  syncWithServerVersion: (serverVersion: string) => Promise<void>;
  clear: () => void;
};

type CachedBootstrap = {
  version: string;
  configs: Configs;
  public_key_text: string;
};

function isCompatible(payload: CachedBootstrap): boolean {
  return (
    !!payload?.version &&
    !!payload.configs &&
    Array.isArray(payload.configs.application?.runtimes) &&
    Array.isArray(payload.configs.application?.capabilities)
  );
}

function readCache(): CachedBootstrap | null {
  try {
    const raw = localStorage.getItem(STORAGE_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as CachedBootstrap;
    if (!isCompatible(parsed)) return null;
    return parsed;
  } catch {
    return null;
  }
}

function writeCache(payload: CachedBootstrap): void {
  try {
    localStorage.setItem(STORAGE_KEY, JSON.stringify(payload));
  } catch {
    return;
  }
}

function clearCache(): void {
  try {
    localStorage.removeItem(STORAGE_KEY);
  } catch {
    return;
  }
}

export const useBootstrapStore = create<BootstrapState>((set, get) => {
  let inflight: Promise<void> | null = null;

  const resolvePluginIcons = async () => {
    const { version, configs, publicKeyText } = get();
    const items = configs?.navigation_items ?? [];
    if (!configs || !version || items.every((item) => item.icon_node !== undefined)) return;

    const library = await import('@/lib/lucide-icons').catch(() => null);
    if (get().configs !== configs) return;

    const resolved = {
      ...configs,
      navigation_items: items.map((item) => ({ ...item, icon_node: library?.findIconNode(item.icon) ?? null })),
    };
    set({ configs: resolved });
    if (library) writeCache({ version, configs: resolved, public_key_text: publicKeyText });
  };

  return {
    version: null,
    configs: null,
    publicKeyText: '',
    status: 'idle',

    hydrateFromCache: () => {
      const cached = readCache();
      if (cached) {
        set({
          version: cached.version,
          configs: cached.configs,
          publicKeyText: cached.public_key_text,
          status: 'ready',
        });
        resolvePluginIcons();
      }
    },

    fetch: async () => {
      if (inflight) return inflight;
      set({ status: get().status === 'ready' ? 'ready' : 'loading' });
      inflight = (async () => {
        try {
          const response = await fetch('/bootstrap', {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
          });
          if (!response.ok) throw new Error(`bootstrap fetch failed: ${response.status}`);
          const payload = (await response.json()) as CachedBootstrap;
          if (!isCompatible(payload)) throw new Error('Incompatible bootstrap catalogue');
          const knownItems = get().configs?.navigation_items ?? [];
          payload.configs.navigation_items = payload.configs.navigation_items.map((item) => ({
            ...item,
            icon_node: knownItems.find((known) => known.icon === item.icon)?.icon_node || undefined,
          }));
          writeCache(payload);
          set({
            version: payload.version,
            configs: payload.configs,
            publicKeyText: payload.public_key_text,
            status: 'ready',
          });
          resolvePluginIcons();
        } catch {
          if (get().status !== 'ready') set({ status: 'error' });
        } finally {
          inflight = null;
        }
      })();
      return inflight;
    },

    syncWithServerVersion: async (serverVersion: string) => {
      const { version, configs, status } = get();
      if (status !== 'error' && configs !== null && version === serverVersion) return;
      await get().fetch();
    },

    clear: () => {
      clearCache();
      set({ version: null, configs: null, publicKeyText: '', status: 'idle' });
    },
  };
});

export function useConfigs(): Configs | null {
  return useBootstrapStore((s) => s.configs);
}

export function usePublicKeyText(): string {
  return useBootstrapStore((s) => s.publicKeyText);
}
