<script setup>
import { ref, computed, onMounted } from 'vue';
import { api, config } from '../api';

const props = defineProps({ state: Object });

const c = computed(() => props.state?.connection || {});

const status = ref(null);
const loading = ref(true);
const error = ref(null);

const platformName = computed(() => ({
    woo: 'WooCommerce',
    fluentcart: 'FluentCart',
}[c.value.platform] || c.value.platform));

const host = computed(() => {
    try { return new URL(c.value.site_url).host; } catch { return c.value.site_url; }
});

// A rejected token means "reconnect", not "something broke" — it's the only
// case where there's a clear action for her to take.
const needsReconnect = computed(() => error.value?.code === 'token_rejected');

async function load() {
    loading.value = true;
    error.value = null;
    try {
        status.value = await api.status();
    } catch (e) {
        error.value = e;
    } finally {
        loading.value = false;
    }
}

onMounted(load);
</script>

<template>
    <div class="bo-card">
        <h1 class="bo-card__title">Connected</h1>
        <p class="bo-muted bo-mb">
            {{ host }} is linked to <strong>{{ c.tenant_name }}</strong> through {{ platformName }}.
        </p>

        <!-- Status -->
        <div v-if="loading" class="bo-stats">
            <div v-for="n in 3" :key="n" class="bo-stat">
                <div class="bo-skel bo-skel--num"></div>
                <div class="bo-skel bo-skel--line" style="width:60%"></div>
            </div>
        </div>

        <div v-else-if="needsReconnect" class="bo-alert">
            <p class="bo-alert__title">BridalOp no longer recognises this connection</p>
            <p class="bo-muted">This usually means it was disconnected in BridalOp, or reconnected from another site.</p>
            <form :action="config.adminPost" method="post" class="bo-actions" style="margin-top:12px">
                <input type="hidden" name="action" value="bridalop_connect" />
                <input type="hidden" name="_wpnonce" :value="config.connectNonce" />
                <input type="hidden" name="platform" :value="c.platform" />
                <button type="submit" class="bo-btn bo-btn--primary">Reconnect</button>
            </form>
        </div>

        <div v-else-if="error" class="bo-alert">
            <p class="bo-alert__title">Couldn't reach BridalOp</p>
            <p class="bo-muted">{{ error.message }}</p>
            <button class="bo-btn bo-btn--outline" style="margin-top:12px" @click="load">Try again</button>
        </div>

        <!-- Require the shape, not just truthiness. Rendering this branch on
             whatever came back is what turned one bad response into a blank
             screen with a console error. -->
        <template v-else-if="status?.catalogue">
            <div class="bo-stats">
                <div class="bo-stat">
                    <div class="bo-stat__n">{{ status.catalogue.linked }}</div>
                    <div class="bo-stat__l">
                        Products live in your store
                        <template v-if="status.catalogue.variants_linked">
                            <br>{{ status.catalogue.variants_linked }} sizes &amp; colours
                        </template>
                    </div>
                </div>
                <div class="bo-stat">
                    <div class="bo-stat__n">{{ status.catalogue.pending }}</div>
                    <div class="bo-stat__l">Flagged, not yet published</div>
                </div>
                <div class="bo-stat">
                    <div class="bo-stat__n">{{ status.orders.imported }}</div>
                    <div class="bo-stat__l">Orders brought in</div>
                </div>
            </div>

            <div v-if="status.orders.needs_attention" class="bo-alert bo-alert--warn">
                <p class="bo-alert__title">
                    {{ status.orders.needs_attention }}
                    {{ status.orders.needs_attention === 1 ? 'order needs' : 'orders need' }} your attention
                </p>
                <p class="bo-muted">
                    These sold online but the item was no longer available — the customer has already paid.
                    Open them in BridalOp to sort out.
                </p>
            </div>

            <div v-if="status.catalogue.failing" class="bo-alert bo-alert--warn">
                <p class="bo-alert__title">{{ status.catalogue.failing }} products failed to sync</p>
                <p class="bo-muted">Check the recent activity below for what went wrong.</p>
            </div>

            <div v-if="!status.catalogue.flagged_for_ecom" class="bo-next">
                <p class="bo-label">Nothing to publish yet</p>
                <p class="bo-muted">
                    Mark products to sell online in BridalOp and they'll appear here.
                    Nothing is published until you flag it.
                </p>
            </div>

            <dl class="bo-facts">
                <div class="bo-fact"><dt>Boutique</dt><dd>{{ c.tenant_name || '—' }}</dd></div>
                <div class="bo-fact"><dt>Store</dt><dd>{{ platformName || '—' }}</dd></div>
                <div class="bo-fact">
                    <dt>Stocked from</dt>
                    <dd>{{ (status.locations || []).map(l => l.name).join(', ') || '—' }}</dd>
                </div>
                <div class="bo-fact"><dt>Connected</dt><dd>{{ c.connected_at || '—' }}</dd></div>
            </dl>

            <div v-if="status.recent_activity?.length" class="bo-activity">
                <p class="bo-label">Recent activity</p>
                <div v-for="(a, i) in status.recent_activity" :key="i" class="bo-act">
                    <span class="bo-act__dot" :class="`bo-act__dot--${a.result}`"></span>
                    <span class="bo-act__msg">{{ a.message || a.action }}</span>
                    <span class="bo-act__at">{{ a.at }}</span>
                </div>
            </div>
        </template>

        <form :action="config.adminPost" method="post" class="bo-actions">
            <input type="hidden" name="action" value="bridalop_disconnect" />
            <input type="hidden" name="_wpnonce" :value="config.connectNonce" />
            <button type="submit" class="bo-btn bo-btn--outline">Disconnect</button>
        </form>

        <p class="bo-fineprint">
            Disconnecting stops the sync and removes the store credentials BridalOp was given.
            Nothing already in your store is deleted.
        </p>
    </div>
</template>
