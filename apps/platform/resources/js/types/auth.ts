export type User = {
    id: string;
    name: string;
    phone: string;
    phone_verified_at: string | null;
    email: string | null;
    avatar?: string;
    two_factor_enabled?: boolean;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

/** The business the back office is working in, if one is chosen. */
export type CurrentBusiness = {
    id: string;
    name: string;
    role: string;
};

export type Auth = {
    user: User;
    business: CurrentBusiness | null;
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};
