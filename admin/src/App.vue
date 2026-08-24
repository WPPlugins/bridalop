<script setup>
import { ref, computed, onMounted } from 'vue';
import { api, config } from './api';
import ConnectCard from './components/ConnectCard.vue';
import ConnectedCard from './components/ConnectedCard.vue';
import CronWarning from './components/CronWarning.vue';

const loading = ref(true);
const error = ref(null);
const state = ref(null);
const notice = ref(config.notice || null);

const connected = computed(() => state.value?.connection?.connected === true);

async function load() {
    loading.value = true;
    error.value = null;
    try {
        state.value = await api.state();
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
}

onMounted(load);
</script>

<template>
    <div class="bo-shell">
        <header class="bo-header">
            <div class="bo-header__inner">
                <img :src="config.logoUrl" alt="BridalOp" class="bo-logo" />
                <span v-if="connected" class="bo-pill bo-pill--ok">Connected</span>
                <span v-else class="bo-pill">Not connected</span>
            </div>
        </header>

        <main class="bo-main">
            <div v-if="notice" class="bo-notice" :class="`bo-notice--${notice.type}`">
                {{ notice.text }}
            </div>

            <!-- Sits outside the branch below on purpose: putting it inside
                 would chain the cards' v-else-if off this condition instead of
                 the loading state, and showing the warning would hide them. -->
            <CronWarning v-if="!loading && state" :cron="state.cron" />

            <!-- Skeleton rather than a spinner: every panel here waits on a
                 remote call, and the perceived-speed difference is large. -->
            <div v-if="loading" class="bo-card">
                <div class="bo-skel bo-skel--title"></div>
                <div class="bo-skel bo-skel--line"></div>
                <div class="bo-skel bo-skel--line" style="width: 70%"></div>
            </div>

            <div v-else-if="error" class="bo-card bo-card--error">
                <h2 class="bo-card__title">Couldn't load</h2>
                <p class="bo-muted">{{ error }}</p>
                <button class="bo-btn bo-btn--outline" @click="load">Try again</button>
            </div>

            <ConnectedCard v-else-if="connected" :state="state" />
            <ConnectCard v-else :state="state" />
        </main>
    </div>
</template>
