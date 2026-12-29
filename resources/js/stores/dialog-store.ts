import { create } from 'zustand';
import type { DialogRegistry, ConsumerProps } from '@/components/dialogs/registry';

export type ActiveDialog = {
  [K in keyof DialogRegistry]: { key: K; props: ConsumerProps<DialogRegistry[K]> };
}[keyof DialogRegistry];

export type NestedDialog = { id: number; dialog: ActiveDialog };

type DialogStore = {
  active: ActiveDialog | null;
  instanceId: number;
  nested: NestedDialog[];
  nestedId: number;
  open: <K extends keyof DialogRegistry>(key: K, props: ConsumerProps<DialogRegistry[K]>) => void;
  openNested: <K extends keyof DialogRegistry>(key: K, props: ConsumerProps<DialogRegistry[K]>) => void;
  close: () => void;
  closeNested: (id: number) => void;
};

let triggerElement: HTMLElement | null = null;
const nestedTriggerElements = new Map<number, HTMLElement | null>();

function focusedElement(): HTMLElement | null {
  return document.activeElement instanceof HTMLElement ? document.activeElement : null;
}

function restoreFocus(trigger: HTMLElement | null, isCurrent: () => boolean) {
  requestAnimationFrame(() => {
    if (isCurrent() && trigger?.isConnected) {
      trigger.focus();
    }
  });
}

export const useDialogStore = create<DialogStore>((set, get) => ({
  active: null,
  instanceId: 0,
  nested: [],
  nestedId: 0,
  open: (key, props) => {
    triggerElement = focusedElement();
    nestedTriggerElements.clear();
    set({ active: { key, props } as ActiveDialog, instanceId: get().instanceId + 1, nested: [] });
  },
  openNested: (key, props) => {
    const id = get().nestedId + 1;
    nestedTriggerElements.set(id, focusedElement());
    set({ nested: [...get().nested, { id, dialog: { key, props } as ActiveDialog }], nestedId: id });
  },
  close: () => {
    const trigger = triggerElement;
    const generation = get().instanceId;
    triggerElement = null;
    nestedTriggerElements.clear();
    set({ active: null, nested: [] });
    restoreFocus(trigger, () => get().instanceId === generation);
  },
  closeNested: (id) => {
    const nested = get().nested;
    if (!nested.some((item) => item.id === id)) {
      return;
    }
    const wasTop = nested[nested.length - 1].id === id;
    const trigger = nestedTriggerElements.get(id) ?? null;
    const generation = get().nestedId;
    nestedTriggerElements.delete(id);
    set({ nested: nested.filter((item) => item.id !== id) });
    if (wasTop) {
      restoreFocus(trigger, () => get().nestedId === generation);
    }
  },
}));
