import { useSyncExternalStore } from 'react';
import { getSnapshot, subscribe, type RegistrySnapshot } from './registry';

/** The add-on registry (routes, tabs, slots); re-renders when an add-on registers or removes something. */
export const useAddonRegistry = (): RegistrySnapshot => useSyncExternalStore(subscribe, getSnapshot);
