<script setup>
import { computed } from 'vue';

const props = defineProps({ cron: Object });

// Only speak up when we actually know something is wrong. 'unknown' means the
// plugin hasn't been installed long enough to judge, and a false alarm about
// the host's configuration is worse than saying nothing.
const show = computed(() => props.cron?.state === 'stalled' && props.cron?.guidance);
const g = computed(() => props.cron?.guidance || {});
</script>

<template>
    <div v-if="show" class="bo-alert bo-alert--warn">
        <p class="bo-alert__title">{{ g.headline }}</p>
        <p class="bo-muted">{{ g.summary }}</p>

        <ul class="bo-steps">
            <li v-for="(step, i) in g.steps" :key="i">{{ step }}</li>
        </ul>

        <p class="bo-muted bo-steps__foot">
            Your online orders still reach BridalOp — they're sent the moment a sale completes,
            not on a schedule. But automatic retries won't run if a send ever fails, and other
            parts of WordPress and WooCommerce rely on this too.
        </p>

        <p v-if="cron.last_run" class="bo-muted bo-steps__foot">
            Last scheduled task ran {{ cron.last_run }}.
        </p>
        <p v-else-if="cron.overdue_events" class="bo-muted bo-steps__foot">
            {{ cron.overdue_events }} scheduled {{ cron.overdue_events === 1 ? 'task is' : 'tasks are' }} waiting to run.
        </p>
    </div>
</template>
