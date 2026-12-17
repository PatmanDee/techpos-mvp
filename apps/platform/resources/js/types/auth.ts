export type User = {
    id: string;
    name: string;
    phone: string | null;
    phone_verified_at: string | null;
    email: string | null;
    avatar?: string;
    two_factor_enabled?: boolean;
    /** ZimOrbit staff with the operator console (ADR 0015). */
    is_platform_operator?: boolean;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

/** The business the back office is working in, if one is chosen. */
export type CurrentBusiness = {
    id: string;
    name: string;
    role: string;
    is_owner: boolean;
};

export type LicenceStatus = 'trial' | 'active' | 'grace' | 'suspended';

/** The current business's licence (ADR 0016), for the banner. */
export type CurrentLicence = {
    status: LicenceStatus;
    plan: string;
    ends_on: string | null;
    days_left: number | null;
    grace_days_left: number | null;
    read_only: boolean;
};

export type Auth = {
    user: User;
    business: CurrentBusiness | null;
    /** Permission values held in the current business (Permission enum). */
    permissions: string[];
    /** Module keys the current business may use (ADR 0016). */
    modules: string[];
    /** Features on for this business but not for every one, such as `payment_checks`. */
    features: string[];
    licence: CurrentLicence | null;
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};
