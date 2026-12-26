import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import toast from 'react-hot-toast';

/**
 * Pages that already render `flash.error` inside their own dialog; a toast on
 * top of it would show the same message twice.
 */
export const PAGES_HANDLING_FLASH_ERROR = ['products/index', 'products/edit'];

/**
 * Pages whose forms already toast every validation error, `session` included. They are not in the list above:
 * the POS does not render `flash.error` itself, so it still needs that toast.
 */
export const PAGES_TOASTING_VALIDATION_ERRORS = ['pos/index'];

/**
 * Single place where the messages the backend flashes (`->with('success' | 'error' |
 * 'warning' | 'info', ...)`) become toasts, as does the `session` validation error
 * (opening a second shift, closing one already closed) that no page shows, so no controller needs a page-level
 * effect for it and a failure can never be silent.
 */
export default function FlashToaster() {
    const { props, component } = usePage<SharedData>();
    const flash = props.flash ?? {};
    const errors = props.errors;
    const sessionError = typeof errors?.session === 'string' ? errors.session : null;
    const handlesErrorItself = PAGES_HANDLING_FLASH_ERROR.includes(component);

    useEffect(() => {
        // The POS tells its own sales, with the change to give back.
        if (component === 'pos/index' && flash.last_sale_id) return;
        if (flash.success) toast.success(flash.success, { id: `flash-success-${flash.success}` });
    }, [flash.success, flash.last_sale_id, component]);

    useEffect(() => {
        if (flash.error && !handlesErrorItself) toast.error(flash.error, { id: `flash-error-${flash.error}` });
    }, [flash.error, handlesErrorItself]);

    useEffect(() => {
        if (PAGES_TOASTING_VALIDATION_ERRORS.includes(component)) return;
        if (sessionError) toast.error(sessionError, { id: `session-error-${sessionError}` });
    }, [errors, sessionError, component]);

    useEffect(() => {
        if (flash.warning) toast(flash.warning, { id: `flash-warning-${flash.warning}`, icon: '⚠️' });
    }, [flash.warning]);

    useEffect(() => {
        if (flash.info) toast(flash.info, { id: `flash-info-${flash.info}`, icon: 'ℹ️' });
    }, [flash.info]);

    return null;
}
