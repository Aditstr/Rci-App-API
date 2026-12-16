<script setup>
import { ref, computed, onMounted, nextTick, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import api from '@/services/api';
import { quotaLabel } from '@/utils/ai-quota';
import { formatMarkdown } from '@/utils/format-markdown';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Card } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { 
    Sparkles, 
    Send, 
    Bot, 
    User, 
    AlertTriangle, 
    Loader2, 
    RefreshCw,
    ArrowRight
} from 'lucide-vue-next';

const route = useRoute();
const auth = useAuthStore();

const MAX_STORED = 100;
const storageKey = computed(() => `rci_ai_chat_${auth.user?.id ?? 'guest'}`);

const greeting = () => ({
    role: 'assistant',
    content: 'Halo! Saya adalah **RCI AI Legal Assistant** siap memberikan analisis awal dan referensi hukum perundang-undangan Indonesia. Ada masalah hukum apa yang bisa saya bantu diskusikan hari ini?',
    time: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
});

const loadStored = (key) => {
    try {
        const saved = JSON.parse(localStorage.getItem(key) || 'null');
        return Array.isArray(saved) && saved.length ? saved : null;
    } catch {
        return null;
    }
};

const messages = ref(loadStored(storageKey.value) ?? [greeting()]);

watch(storageKey, (nextKey) => {
    messages.value = loadStored(nextKey) ?? [greeting()];
});

watch(messages, (value) => {
    try {
        localStorage.setItem(storageKey.value, JSON.stringify(value.slice(-MAX_STORED)));
    } catch {
        // storage full or unavailable; chat still works in memory
    }
}, { deep: true });

const resetChat = () => {
    if (sending.value) return;
    messages.value = [greeting()];
    usage.value = null;
};

const inputPrompt = ref('');
const sending = ref(false);
const chatContainer = ref(null);
const usage = ref(null);

const quotaText = computed(() => quotaLabel(usage.value));

const errorMessage = (err) => {
    const status = err.response?.status;
    const server = err.response?.data?.message;

    if (status === 401) {
        return 'Sesi Anda berakhir. Silakan login kembali untuk melanjutkan.';
    }

    if (status === 403) {
        return server || 'AI Assistant hanya tersedia untuk member dengan subscription aktif.';
    }

    if (status === 429) {
        return server || 'Kuota pertanyaan AI hari ini sudah habis. Kuota diperbarui pukul 00.00 WIB.';
    }

    if (status === 503) {
        return server || 'Layanan AI sedang tidak tersedia. Silakan coba lagi sesaat lagi.';
    }

    return server || 'Terjadi kendala jaringan saat menghubungi layanan AI. Silakan coba kembali sesaat lagi.';
};

const suggestions = [
    'Syarat sah perjanjian menurut Pasal 1320 KUHPerdata',
    'Langkah hukum menghadapi somasi wanprestasi',
    'Hak karyawan jika terkena PHK sepihak UU Cipta Kerja',
    'Prosedur pendaftaran hak paten atau merek dagang',
];

const scrollToBottom = async () => {
    await nextTick();
    if (chatContainer.value) {
        chatContainer.value.scrollTop = chatContainer.value.scrollHeight;
    }
};

const handleSend = async (customText = null) => {
    const query = (customText || inputPrompt.value).trim();
    if (!query || sending.value) return;

    inputPrompt.value = '';
    const nowTime = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

    messages.value.push({
        role: 'user',
        content: query,
        time: nowTime,
    });
    scrollToBottom();

    sending.value = true;
    try {
        // Choose endpoint: /chat/send (freemium) or /rci/chat (authenticated)
        const endpoint = auth.isAuthenticated ? '/rci/chat' : '/chat/send';
        const response = await api.post(endpoint, {
            message: query,
            question: query, // support both schemas
        });

        const reply = [
            response.data.data?.answer,
            response.data.data?.reply,
            response.data.answer,
            response.data.reply,
        ].find((value) => typeof value === 'string' && value.trim());

        usage.value = response.data.usage ?? null;

        messages.value.push({
            role: 'assistant',
            content: reply || 'Maaf, jawaban AI belum tersedia. Silakan coba kembali.',
            time: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
            isError: !reply,
        });
    } catch (err) {
        const status = err.response?.status;
        const tier = err.response?.data?.tier;
        let action = null;

        // 403 means no membership, not an exhausted quota; do not show a quota label for it.
        if (status === 429 || status === 503) {
            usage.value = err.response?.data?.usage ?? usage.value;
        }

        if (status === 403) {
            action = tier === 'guest'
                ? { to: '/login', label: 'Masuk ke akun' }
                : { to: '/client/membership', label: 'Lihat halaman membership' };
        } else if (status === 401) {
            action = { to: '/login', label: 'Masuk kembali' };
        }

        messages.value.push({
            role: 'assistant',
            content: errorMessage(err),
            time: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
            isError: true,
            action,
        });
    } finally {
        sending.value = false;
        scrollToBottom();
    }
};

onMounted(() => {
    scrollToBottom();
    if (route.query.q) {
        inputPrompt.value = String(route.query.q);
        handleSend();
    }
});
</script>

<template>
    <div class="min-h-screen bg-[#fafafa] py-6 px-4 sm:px-8 flex flex-col items-center">
        <div class="w-full max-w-5xl flex-1 flex flex-col">
            <!-- Header bar -->
            <div class="flex items-center justify-between bg-[#f7f6f2] p-4 sm:p-6 rounded-[28px] border border-black/10 shadow-sm mb-4">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-2xl bg-[#fc5000] text-white flex items-center justify-center shadow-md">
                        <Sparkles class="w-5 h-5" />
                    </div>
                    <div>
                        <h2 class="font-display text-xl sm:text-2xl font-bold tracking-tight text-[#070607]">
                            KONSULTASI AI HUKUM
                        </h2>
                        <p class="text-xs text-black/50">
                            Model Analisis Regulasi & Peraturan Perundang-Undangan Indonesia
                        </p>
                        <p v-if="quotaText" class="text-xs font-semibold text-[#fc5000] mt-1">
                            {{ quotaText }}
                        </p>
                    </div>
                </div>

                <div class="flex items-center gap-2">
                    <Button
                        v-if="messages.length > 1"
                        type="button"
                        variant="outline"
                        size="sm"
                        class="gap-1.5 text-xs min-h-[44px]"
                        :disabled="sending"
                        @click="resetChat"
                    >
                        <RefreshCw class="w-3.5 h-3.5" />
                        Percakapan baru
                    </Button>
                    <Badge variant="secondary" class="gap-1.5 text-xs">
                        <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                        Online
                    </Badge>
                </div>
            </div>

            <!-- Chat message container -->
            <Card class="flex-1 bg-[#f7f6f2] p-4 sm:p-6 rounded-[32px] border-black/10 shadow-sm flex flex-col min-h-[500px] max-h-[70vh] overflow-hidden">
                <!-- Message stream -->
                <div ref="chatContainer" class="flex-1 overflow-y-auto space-y-4 pr-2">
                    <div
                        v-for="(msg, index) in messages"
                        :key="index"
                        :class="[
                            'flex gap-3 max-w-[85%] sm:max-w-[75%]',
                            msg.role === 'user' ? 'ml-auto flex-row-reverse' : ''
                        ]"
                    >
                        <Avatar class="h-8 w-8 shrink-0 mt-1">
                            <AvatarFallback :class="msg.role === 'user' ? 'bg-[#070607]' : 'bg-[#fc5000]'">
                                <User v-if="msg.role === 'user'" class="w-4 h-4 text-white" />
                                <Bot v-else class="w-4 h-4 text-white" />
                            </AvatarFallback>
                        </Avatar>

                        <div
                            :class="[
                                'p-4 rounded-3xl text-sm leading-relaxed shadow-xs',
                                msg.role === 'user'
                                    ? 'bg-[#fc5000] text-white rounded-tr-none whitespace-pre-line'
                                    : msg.isError
                                    ? 'bg-red-50 text-red-700 border border-red-200 rounded-tl-none whitespace-pre-line'
                                    : 'bg-white text-[#070607] border border-black/5 rounded-tl-none'
                            ]"
                        >
                            <div v-if="msg.role === 'assistant' && !msg.isError" v-html="formatMarkdown(msg.content)" />
                            <template v-else>{{ msg.content }}</template>
                            <router-link
                                v-if="msg.action"
                                :to="msg.action.to"
                                class="inline-flex items-center gap-1.5 mt-2 py-1.5 text-xs font-semibold underline underline-offset-4 min-h-[44px]"
                            >
                                {{ msg.action.label }}
                                <ArrowRight class="w-3.5 h-3.5" />
                            </router-link>
                            <div
                                :class="[
                                    'text-[10px] mt-2 text-right',
                                    msg.role === 'user' ? 'text-white/70' : 'text-black/40'
                                ]"
                            >
                                {{ msg.time }}
                            </div>
                        </div>
                    </div>

                    <!-- Typing indicator -->
                    <div v-if="sending" class="flex gap-3 max-w-[75%]">
                        <Avatar class="h-8 w-8 shrink-0">
                            <AvatarFallback class="bg-[#fc5000]">
                                <Bot class="w-4 h-4 text-white" />
                            </AvatarFallback>
                        </Avatar>
                        <div class="p-4 rounded-3xl rounded-tl-none bg-white border border-black/5 flex items-center gap-2 text-xs text-black/50">
                            <Loader2 class="w-4 h-4 animate-spin text-[#fc5000]" />
                            <span>Menganalisis regulasi hukum terkait...</span>
                        </div>
                    </div>
                </div>

                <!-- Suggestions chips -->
                <div class="pt-4 border-t border-black/5 mt-4">
                    <p class="text-[11px] font-semibold text-black/40 uppercase mb-2">Contoh Topik Cepat:</p>
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-for="s in suggestions"
                            :key="s"
                            type="button"
                            @click="handleSend(s)"
                            class="text-xs bg-white hover:bg-[#fc5000]/10 hover:text-[#fc5000] text-black/70 px-3 py-1.5 rounded-full border border-black/10 transition-colors text-left"
                        >
                            {{ s }}
                        </button>
                    </div>
                </div>

                <!-- Input area -->
                <div class="pt-4">
                    <form @submit.prevent="handleSend()" class="flex items-center gap-2">
                        <Input
                            v-model="inputPrompt"
                            placeholder="Tulis pertanyaan hukum Anda di sini..."
                            class="flex-1 bg-white border-black/15 shadow-none"
                            :disabled="sending"
                        />
                        <Button
                            type="submit"
                            size="icon"
                            class="h-12 w-12 rounded-full shrink-0 shadow-sm"
                            :disabled="sending || !inputPrompt.trim()"
                        >
                            <Send class="w-5 h-5" />
                        </Button>
                    </form>

                    <!-- Disclaimer -->
                    <div class="flex items-center gap-1.5 justify-center mt-3 text-[11px] text-black/45 text-center">
                        <AlertTriangle class="w-3.5 h-3.5 text-[#fc5000] shrink-0" />
                        <span>Jawaban AI bersifat informasi awal dan bukan nasihat hukum mengikat secara formal.</span>
                    </div>
                </div>
            </Card>
        </div>
    </div>
</template>
