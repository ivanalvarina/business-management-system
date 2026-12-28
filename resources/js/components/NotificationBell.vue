<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { Bell } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { read, readAll } from '@/routes/notifications';

const page = usePage();

const notifications = computed(() => page.props.notifications);
const unreadCount = computed(() => notifications.value?.unread_count ?? 0);

const openNotification = (id: string) => router.visit(read(id));
const markAllRead = () =>
    router.visit(readAll(), { preserveScroll: true, preserveState: true });
</script>

<template>
    <DropdownMenu v-if="notifications">
        <DropdownMenuTrigger as-child>
            <Button
                variant="ghost"
                size="icon"
                class="relative"
                :aria-label="
                    unreadCount
                        ? `Notifications, ${unreadCount} unread`
                        : 'Notifications'
                "
            >
                <Bell class="size-5" />
                <span
                    v-if="unreadCount"
                    class="absolute -top-0.5 -right-0.5 flex min-w-4 items-center justify-center rounded-full bg-destructive px-1 text-[10px] leading-4 font-semibold text-white"
                >
                    {{ unreadCount > 99 ? '99+' : unreadCount }}
                </span>
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="w-80">
            <div class="flex items-center justify-between gap-2 pr-2">
                <DropdownMenuLabel>Notifications</DropdownMenuLabel>
                <button
                    v-if="unreadCount"
                    type="button"
                    class="text-xs text-muted-foreground underline-offset-2 hover:underline"
                    @click="markAllRead"
                >
                    Mark all read
                </button>
            </div>
            <DropdownMenuSeparator />
            <p
                v-if="notifications.recent.length === 0"
                class="px-2 py-4 text-center text-sm text-muted-foreground"
            >
                No notifications yet.
            </p>
            <DropdownMenuItem
                v-for="notification in notifications.recent"
                :key="notification.id"
                class="flex items-start gap-2"
                @click="openNotification(notification.id)"
            >
                <span
                    class="mt-1.5 size-2 shrink-0 rounded-full"
                    :class="notification.read ? 'bg-transparent' : 'bg-sky-500'"
                    aria-hidden="true"
                />
                <span class="min-w-0">
                    <span
                        class="block text-sm"
                        :class="{ 'font-semibold': !notification.read }"
                    >
                        {{ notification.title }}
                    </span>
                    <span class="block text-xs text-muted-foreground">
                        {{ notification.message }}
                    </span>
                    <span class="block text-[11px] text-muted-foreground">
                        {{ notification.created_at }}
                    </span>
                </span>
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
