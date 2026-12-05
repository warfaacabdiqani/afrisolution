import { onMounted, onUnmounted, ref } from 'vue';

export function useDetailsMenu() {
    const menuRef = ref(null);

    function closeMenu() {
        if (menuRef.value) {
            menuRef.value.open = false;
        }
    }

    function handlePointerDown(event) {
        if (menuRef.value?.open && !menuRef.value.contains(event.target)) {
            menuRef.value.open = false;
        }
    }

    function handleKeyDown(event) {
        if (event.key === 'Escape' && menuRef.value?.open) {
            menuRef.value.open = false;
        }
    }

    onMounted(() => {
        document.addEventListener('pointerdown', handlePointerDown);
        document.addEventListener('keydown', handleKeyDown);
    });

    onUnmounted(() => {
        document.removeEventListener('pointerdown', handlePointerDown);
        document.removeEventListener('keydown', handleKeyDown);
    });

    return { menuRef, closeMenu };
}
