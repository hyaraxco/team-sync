import axios from "axios";
import Cookies from "js-cookie";
import { getActivePinia } from "pinia";

const DEFAULT_DEV_API_BASE_URL = "http://localhost:8000/api/v1";
const MISSING_PROD_BASE_URL_ERROR = "Missing VITE_API_BASE_URL in production configuration.";

function resolveApiBaseUrl(env = import.meta.env) {
    const configured = typeof env?.VITE_API_BASE_URL === "string" ? env.VITE_API_BASE_URL.trim() : "";
    if (configured) {
        return configured;
    }

    return env?.PROD ? undefined : DEFAULT_DEV_API_BASE_URL;
}

function createAxiosInstance(env = import.meta.env) {
    const baseURL = resolveApiBaseUrl(env);
    const isMissingProdBaseUrl = Boolean(env?.PROD && !baseURL);

    if (isMissingProdBaseUrl) {
        console.error(MISSING_PROD_BASE_URL_ERROR);
    }

    const instance = axios.create({
        baseURL,
        headers: {
            "X-Requested-With": "XMLHttpRequest",
            "Content-Type": "application/json",
            Accept: "application/json",
        },
    });

    instance.interceptors.request.use((config) => {
        if (isMissingProdBaseUrl) {
            return Promise.reject(new Error(MISSING_PROD_BASE_URL_ERROR));
        }

        const token = Cookies.get("token");
        if (token) {
            config.headers.Authorization = `Bearer ${token}`;
        }

        return config;
    });

    instance.interceptors.response.use(
        (response) => response,
        async (error) => {
            if (error.response && error.response.status === 401) {
                const pinia = getActivePinia();
                try {
                    if (pinia) {
                        const { useAuthStore } = await import("@/stores/auth");
                        useAuthStore(pinia).clearSession();
                    }
                } catch {
                    // A failed auth chunk must not prevent cookie cleanup or redirect.
                } finally {
                    Cookies.remove("token", { path: "/" });
                }
                if (window.location.pathname !== "/auth/login") {
                    window.location.href = "/auth/login";
                }
            }
            return Promise.reject(error);
        },
    );

    return instance;
}

const axiosInstance = createAxiosInstance();

export { axiosInstance, createAxiosInstance, resolveApiBaseUrl };
