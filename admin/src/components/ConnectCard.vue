<script setup>
import { ref, computed } from 'vue';
import { config } from '../api';

const props = defineProps({ state: Object });

const platforms = computed(() => props.state?.platforms || []);
// Detected here, but BridalOp can't sync it yet. Said plainly rather than
// dressed up as a feature — a promise we can't keep today costs more later.
const pending = computed(() => props.state?.pending || []);
const selected = ref(props.state?.suggested || null);

// Both installed means no default. Syncing into two storefronts would draw
// down one pool of stock, and the first she'd hear of it is a double-sold gown.
const mustChoose = computed(() => platforms.value.length > 1);
const canConnect = computed(() => !!selected.value);
</script>

<template>
    <div class="bo-card">
        <h1 class="bo-card__title">Connect your store</h1>
        <p class="bo-muted bo-mb">
            Sell the gowns and accessories you've flagged in BridalOp through your own website,
            with stock kept in step with what's actually on your racks.
        </p>

        <div v-if="!platforms.length" class="bo-empty">
            <p class="bo-empty__title">No store found</p>
            <p class="bo-muted">
                BridalOp syncs with WooCommerce. Install and activate it, then come back
                to this page.
            </p>
            <p v-if="pending.length" class="bo-muted bo-mt-sm">
                We can see {{ pending.join(', ') }} on this site. Support for it is on the
                way, but BridalOp can't sync with it yet.
            </p>
        </div>

        <template v-else>
            <p class="bo-label">
                {{ mustChoose ? 'Which store should BridalOp sync with?' : 'Store detected' }}
            </p>
            <p v-if="mustChoose" class="bo-muted bo-mb-sm">
                You have both installed. Pick one — syncing to both would let the same gown
                sell twice.
            </p>

            <div class="bo-options">
                <label
                    v-for="p in platforms"
                    :key="p.key"
                    class="bo-option"
                    :class="{ 'bo-option--on': selected === p.key }"
                >
                    <input type="radio" :value="p.key" v-model="selected" />
                    <span class="bo-option__name">{{ p.name }}</span>
                    <span v-if="!mustChoose" class="bo-option__hint">detected</span>
                </label>
            </div>

            <form :action="config.adminPost" method="post" class="bo-actions">
                <input type="hidden" name="action" value="bridalop_connect" />
                <input type="hidden" name="_wpnonce" :value="config.connectNonce" />
                <input type="hidden" name="platform" :value="selected" />
                <button type="submit" class="bo-btn bo-btn--primary" :disabled="!canConnect">
                    Connect to BridalOp
                </button>
            </form>

            <p v-if="pending.length" class="bo-muted bo-mt-sm">
                We can also see {{ pending.join(', ') }} here. Support for it is on the way,
                but BridalOp can't sync with it yet.
            </p>

            <p class="bo-fineprint">
                You'll be sent to BridalOp to approve the connection, then brought straight back.
                There's nothing to copy or paste.
            </p>
        </template>
    </div>
</template>
