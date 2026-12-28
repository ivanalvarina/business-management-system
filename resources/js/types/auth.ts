export type User = {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    two_factor_enabled?: boolean;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

export type Auth = {
    user: User;
    permissions: string[];
};

export type CompanyContextCompany = {
    id: number;
    company_code: string;
    company_name: string;
    logo_url: string | null;
};

export type CompanyContext = {
    current: CompanyContextCompany | null;
    options: CompanyContextCompany[];
};

export type AppNotification = {
    id: string;
    title: string;
    message: string;
    read: boolean;
    created_at: string | null;
};

export type NotificationSummary = {
    unread_count: number;
    recent: AppNotification[];
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};

export type TwoFactorConfigContent = {
    title: string;
    description: string;
    buttonText: string;
};
