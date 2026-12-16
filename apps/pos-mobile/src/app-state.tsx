import type { PowerSyncDatabase } from '@powersync/react-native';
import {
    createContext,
    useCallback,
    useContext,
    useEffect,
    useMemo,
    useRef,
    useState,
    type ReactNode,
    type RefObject,
} from 'react';
import { AppState } from 'react-native';
import { setSetting } from './db/database';
import type { Standing } from './leave/leave';
import { awayTooLong, idleTooLong } from './lock';
import { saveMark, type Session } from './session';
import type { Appearance } from './theme';

/**
 * Who is selling on this till, and when it locks (ADR 0025 section 2): after
 * 2 minutes without a touch, and after more than 30 seconds in the
 * background. Locking only forgets the cashier; the cart and every saved
 * sale stay.
 */
export type Cashier = { membershipId: string; name: string };

type AppContextValue = {
    db: PowerSyncDatabase;
    session: Session | null;
    setSession: (session: Session) => void;
    cashier: Cashier | null;
    unlock: (cashier: Cashier) => void;
    lock: () => void;
    /** Call on every touch; restarts the idle timer. */
    touch: () => void;
    appearance: Appearance;
    setAppearance: (appearance: Appearance) => void;
    /** DEV-02, ADR 0025 slice 19: anything but "active" may not sell. */
    standing: Standing;
    setStanding: (standing: Standing) => void;
    /** The server refused this till's token: stop selling, keep everything. */
    retire: () => void;
    /** True while a sign-out is running and settles the outcome itself. */
    leaving: RefObject<boolean>;
    /** The till was cleared: start the app again at Register. */
    onCleared: () => void;
};

const AppContext = createContext<AppContextValue | null>(null);

export function AppProvider({
    db,
    initialSession,
    initialAppearance,
    initialStanding,
    onCleared,
    children,
}: {
    db: PowerSyncDatabase;
    initialSession: Session | null;
    initialAppearance: Appearance;
    initialStanding: Standing;
    onCleared: () => void;
    children: ReactNode;
}) {
    const [session, setSession] = useState(initialSession);
    const [cashier, setCashier] = useState<Cashier | null>(null);
    const [appearance, setAppearanceState] = useState(initialAppearance);
    const [standing, setStandingState] = useState(initialStanding);
    const leaving = useRef(false);
    const lastActivity = useRef(Date.now());
    const wentAway = useRef<number | null>(null);

    const lock = useCallback(() => setCashier(null), []);
    const setStanding = useCallback((next: Standing) => {
        setStandingState(next);

        if (next !== 'active') {
            setCashier(null);
        }
    }, []);
    const retire = useCallback(() => {
        if (leaving.current) {
            return;
        }

        setStanding('retired');
        void saveMark('retired');
    }, [setStanding]);
    const touch = useCallback(() => {
        lastActivity.current = Date.now();
    }, []);
    const unlock = useCallback((next: Cashier) => {
        lastActivity.current = Date.now();
        setCashier(next);
    }, []);

    useEffect(() => {
        if (cashier === null) {
            return;
        }

        const timer = setInterval(() => {
            if (idleTooLong(lastActivity.current, Date.now())) {
                setCashier(null);
            }
        }, 5_000);

        return () => clearInterval(timer);
    }, [cashier]);

    useEffect(() => {
        const subscription = AppState.addEventListener('change', (state) => {
            if (state === 'active') {
                if (awayTooLong(wentAway.current, Date.now())) {
                    setCashier(null);
                }

                wentAway.current = null;
                lastActivity.current = Date.now();
            } else {
                wentAway.current ??= Date.now();
            }
        });

        return () => subscription.remove();
    }, []);

    const setAppearance = useCallback(
        (next: Appearance) => {
            setAppearanceState(next);
            void setSetting(db, 'appearance', next);
        },
        [db],
    );

    const value = useMemo(
        () => ({
            db,
            session,
            setSession,
            cashier,
            unlock,
            lock,
            touch,
            appearance,
            setAppearance,
            standing,
            setStanding,
            retire,
            leaving,
            onCleared,
        }),
        [
            db,
            session,
            cashier,
            unlock,
            lock,
            touch,
            appearance,
            setAppearance,
            standing,
            setStanding,
            retire,
            onCleared,
        ],
    );

    return <AppContext.Provider value={value}>{children}</AppContext.Provider>;
}

export function useApp(): AppContextValue {
    const value = useContext(AppContext);

    if (value === null) {
        throw new Error('useApp needs an AppProvider.');
    }

    return value;
}

/** The registered session; only for screens behind the register guard. */
export function useSession(): Session {
    const { session } = useApp();

    if (session === null) {
        throw new Error('This screen needs a registered till.');
    }

    return session;
}
