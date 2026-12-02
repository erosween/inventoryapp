<style>
    .pull-refresh-indicator {
        position: fixed;
        z-index: 1065;
        top: calc(var(--pull-refresh-top, 0px) + 12px);
        left: 50%;
        display: flex;
        align-items: center;
        gap: 8px;
        max-width: calc(100vw - 32px);
        padding: 9px 14px;
        border: 1px solid rgba(226, 232, 240, 0.95);
        border-radius: 999px;
        background: #fff;
        color: var(--ink-soft, #334155);
        box-shadow: 0 12px 28px rgba(15, 23, 42, 0.18);
        font-size: 0.72rem;
        font-weight: 800;
        opacity: 0;
        pointer-events: none;
        transform: translate(-50%, -135%);
        transition: transform 0.16s ease, opacity 0.16s ease;
    }

    .pull-refresh-indicator.is-visible {
        opacity: 1;
        transform: translate(-50%, var(--pull-offset, 0px));
    }

    .pull-refresh-indicator.is-ready {
        color: var(--primary);
    }

    .pull-refresh-indicator.is-ready i {
        transform: rotate(180deg);
    }

    .pull-refresh-indicator.is-refreshing i {
        animation: pull-refresh-spin 0.75s linear infinite;
    }

    @keyframes pull-refresh-spin {
        to { transform: rotate(360deg); }
    }
    @media (prefers-reduced-motion: reduce) {
        .pull-refresh-indicator {
            transition: none;
        }

        .pull-refresh-indicator.is-refreshing i {
            animation: none;
        }
    }
</style>
