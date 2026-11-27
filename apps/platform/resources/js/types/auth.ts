export type User = {
    id: string;
    name: string;
    phone: string | null;
    phone_verified_at: string | null;
    email: string | null;
    avatar?: string;
    two_factor_enabled?: boolean;
    /** Techpos staff with the operator console (ADR 0015). */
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

export type Auth = {
    user: User;
    business: CurrentBusiness | null;
    /** Permission values held in the current business (Permission enum). */
    permissions: string[];
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};
