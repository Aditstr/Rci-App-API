import axios from 'axios';

const api = axios.create({
    baseURL: '/api/v1',
    headers: {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
    },
});

// Request interceptor: attach token from localStorage
api.interceptors.request.use(
    (config) => {
        const token = localStorage.getItem('rci_token');
        if (token) {
            config.headers.Authorization = `Bearer ${token}`;
        }
        return config;
    },
    (error) => Promise.reject(error)
);

const PUBLIC_OR_AUTH_PATHS = [
    '/',
    '/login',
    '/register',
    '/forgot-password',
    '/reset-password',
    '/check-email',
    '/auth/verified',
    '/auth/google/callback',
    '/client/ai-chat',
    '/kritik-saran',
];

// Response interceptor: handle 401 unauthenticated
api.interceptors.response.use(
    (response) => response,
    (error) => {
        if (error.response && error.response.status === 401) {
            localStorage.removeItem('rci_token');
            localStorage.removeItem('rci_user');
            Object.keys(localStorage)
                .filter((key) => key.startsWith('rci_ai_chat'))
                .forEach((key) => localStorage.removeItem(key));

            if (!PUBLIC_OR_AUTH_PATHS.includes(window.location.pathname)) {
                window.location.href = '/login';
            }
        }
        return Promise.reject(error);
    }
);

export default api;
