# AI activity log + Undo — extension API for add-ons (1.4.0)

Spec: `servio-audit-v1` (`/workspace/.specs/ACTION-AUDIT-LOG-SPEC.md`).

## What you get for free

Every call of every tool of your module is recorded by the bridge (`Module_Base::execute_tool`, the REST endpoint, the
in-process gateway, confirmed executions) — nothing to add. A write tool without an undo handler is shown as
"Cannot be undone" with the reason `no_handler`.

## Declare that a tool cannot be undone (and why)

```php
$this->register_tool( 'sendNewsletter', array(
    // …
    'not_undoable' => 'mail_sent', // mail_sent | notification_sent | financial | external_call | permanent_delete | user_account | settings
) );
```

## Register an undo handler

Either in `register_tool()`:

```php
'undo' => array(
    'label'       => __( 'Restore the previous price', 'my-addon' ),
    'capture'     => function ( array $args, int $user_id ) {         // read-only, right BEFORE the write, as the same user
        $p = wc_get_product( (int) $args['product_id'] );
        return $p ? array( 'id' => $p->get_id(), 'price' => $p->get_regular_price() ) : null;
    },
    'target'      => function ( array $args, $result, $before ) {     // the item, for the log and conflict checks
        return array( 'type' => 'product', 'id' => (int) $args['product_id'], 'label' => get_the_title( (int) $args['product_id'] ) );
    },
    'fingerprint' => function ( array $target ) {                     // state of the fields your tool changes (null = gone)
        $p = wc_get_product( (int) $target['id'] );
        return $p ? $p->get_regular_price() : null;
    },
    'undo'        => function ( array $entry ) {                      // AS the undoing user, through the screen's function
        if ( ! current_user_can( 'edit_product', (int) $entry['target']['id'] ) ) {
            return new WP_Error( 'forbidden', 'You may not edit this product.', array( 'status' => 403 ) );
        }
        $p = wc_get_product( (int) $entry['target']['id'] );
        $p->set_regular_price( $entry['before']['price'] );
        $p->save();                                                    // = what the product screen does
        return true;
    },
    'destructive' => false,          // true when the reverse removes something → the agent path needs the user's confirmation
    'notes'       => array(),        // side effects that stay: mail_sent, notification_sent, published …
),
```

or from anywhere before the first call:

```php
add_filter( 'goldtwmcp_undo_handlers', function ( $handlers ) {
    $handlers['woocommerce.updateProductPrice'] = array( /* same keys */ );
    return $handlers;
} );
// or \GoldtWebMCP\Core\Undo_Registry::register( 'woocommerce.updateProductPrice', array( … ) );
```

Rules (checked in review, SEC-26): `capture` never writes; `undo` uses the same function / service the WordPress or
plugin screen uses (with its hooks and side effects) and the same capability check; never write tables or meta directly.
Optional keys: `undoable` — `callable( $args, $result, $before ): string` returns a reason code when a successful call still
cannot be undone (e.g. a forced delete); `needs_before` — false for create tools that need no snapshot.

## What the bridge does around your handler

- Conflict: the fingerprint is stored right after the write; before undo it is computed again — different → 409
  `undo_conflict` (the screen offers "Undo anyway", the agent path needs the user's confirmation). A later undoable action
  on the same item must be undone first.
- Permission: the row's own user or an administrator; then your handler's native check decides.
- The undo is logged as its own row (`undo_of`), the original becomes `undone`; snapshots are erased when the undo
  window closes (default 30 days) or after the undo.
- Hooks: `goldtwmcp_action_undone( $row, $opts )`, `goldtwmcp_audit_redact_keys` (extra secret key patterns).
