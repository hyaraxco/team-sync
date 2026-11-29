<script setup>
import { computed, onMounted } from "vue";
import MainCard from "@/components/common/MainCard.vue";
import StatusBadge from "@/components/common/StatusBadge.vue";
import Alert from "@/components/common/Alert.vue";
import { can } from "@/helpers/permissionHelper";
import { useSetupStore } from "@/stores/setup";
import { formatDate } from "@/utils/dateUtils";

const setupStore = useSetupStore();
const canViewLicense = computed(() => can("license-view"));

const currentLicense = computed(() => setupStore.currentLicense ?? null);
const isLoadingLicense = computed(() => Boolean(setupStore.currentLicenseLoading));
const licenseError = computed(() => setupStore.error ?? null);
const formattedFeatures = computed(() => {
    const features = currentLicense.value?.features;
    if (!Array.isArray(features)) return [];
    return features.map((feature) => String(feature).replace(/[_-]+/g, " "));
});

onMounted(async () => {
    if (!canViewLicense.value) {
        return;
    }
    try {
        await setupStore.fetchCurrentLicense();
    } catch {
        // setupStore.error captures the message for the Alert below.
    }
});
</script>

<template>
    <div class="max-w-4xl space-y-6 pb-10">
        <MainCard>
            <div class="space-y-3">
                <h1 class="text-xl sm:text-2xl font-extrabold text-brand-dark">License management</h1>
                <p class="text-sm sm:text-base text-brand-light leading-relaxed">
                    Team Sync uses license keys to enable features and set the user limit. No public plans,
                    billing terms, or purchase route are currently configured.
                </p>
                <p class="text-sm sm:text-base text-brand-light leading-relaxed">
                    This page does not offer plan selection or license purchases. Contact your Team Sync
                    administrator about your organization's license.
                </p>
            </div>
        </MainCard>

        <MainCard v-if="canViewLicense">
            <div class="space-y-5">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-brand-border pb-4">
                    <div>
                        <h2 class="text-base sm:text-lg font-bold text-brand-dark">Current organization license</h2>
                        <p class="text-sm text-brand-light">
                            Active license terms verified from the system registry.
                        </p>
                    </div>
                    <StatusBadge
                        v-if="currentLicense && !isLoadingLicense"
                        :value="currentLicense.is_active ? 'active' : 'inactive'"
                        type="status"
                    />
                </div>

                <div v-if="isLoadingLicense" role="status" class="py-4 text-sm text-brand-light">
                    Loading current license details...
                </div>

                <Alert
                    v-else-if="licenseError"
                    type="danger"
                    title="Unable to load license"
                    :message="licenseError"
                    :show="true"
                />

                <div v-else-if="currentLicense" class="space-y-5">
                    <dl class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div class="rounded-xl border border-brand-border bg-[var(--color-surface-raised)] p-4">
                            <dt class="text-xs font-semibold text-brand-light">Organization</dt>
                            <dd class="mt-1 text-sm sm:text-base font-bold text-brand-dark break-words">
                                {{ currentLicense.company_name || "Not set" }}
                            </dd>
                        </div>

                        <div class="rounded-xl border border-brand-border bg-[var(--color-surface-raised)] p-4">
                            <dt class="text-xs font-semibold text-brand-light">User seat usage</dt>
                            <dd class="mt-1 text-sm sm:text-base font-bold text-brand-dark tabular-nums">
                                {{ currentLicense.current_users ?? 0 }} / {{ currentLicense.max_users ?? 0 }} users
                            </dd>
                        </div>

                        <div class="rounded-xl border border-brand-border bg-[var(--color-surface-raised)] p-4">
                            <dt class="text-xs font-semibold text-brand-light">Valid until</dt>
                            <dd class="mt-1 text-sm sm:text-base font-bold text-brand-dark tabular-nums">
                                {{ currentLicense.expires_at ? formatDate(currentLicense.expires_at) : "Not set" }}
                            </dd>
                        </div>

                        <div class="rounded-xl border border-brand-border bg-[var(--color-surface-raised)] p-4">
                            <dt class="text-xs font-semibold text-brand-light">Contact email</dt>
                            <dd class="mt-1 text-sm sm:text-base font-bold text-brand-dark break-all">
                                {{ currentLicense.contact_email || "Not set" }}
                            </dd>
                        </div>
                    </dl>

                    <div v-if="formattedFeatures.length > 0" class="space-y-2">
                        <h3 class="text-sm font-semibold text-brand-dark">Enabled modules</h3>
                        <ul class="flex flex-wrap gap-2">
                            <li
                                v-for="feature in formattedFeatures"
                                :key="feature"
                                class="rounded-md border border-brand-border bg-[var(--color-surface-overlay)] px-2.5 py-1 text-xs font-semibold text-brand-dark capitalize"
                            >
                                {{ feature }}
                            </li>
                        </ul>
                    </div>
                </div>

                <p v-else class="text-sm text-brand-light">
                    No active license record is currently registered for this instance.
                </p>
            </div>
        </MainCard>
    </div>
</template>
