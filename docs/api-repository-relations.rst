API: Advanced Repository Relations
==================================

DBLayer repository relations are explicit projections over ``TableRepository``
classes. They remain eager-only and do not introduce mutable model instances,
lazy relation properties, identity maps, or unit-of-work behavior.

Through Relations
-----------------

Use ``Relation::hasManyThrough()`` and ``Relation::hasOneThrough()`` when a
parent reaches the final repository through an intermediate repository.

.. code-block:: php

   final class Country extends TableRepository
   {
       protected static string $table = 'countries';

       protected static function relations(): array
       {
           return [
               'posts' => Relation::hasManyThrough(
                   Post::class,
                   User::class,
                   firstKey: 'country_id',
                   secondKey: 'user_id',
                   localKey: 'id',
                   secondLocalKey: 'id',
               ),
           ];
       }
   }

The key mapping is:

- parent ``localKey`` -> intermediate ``firstKey``
- intermediate ``secondLocalKey`` -> related ``secondKey``

Execution is performed in bounded repository-aware phases. The intermediate and
final ``TableRepository`` policies remain active, including global scopes,
tenancy, soft-delete visibility, casts, and configured query constraints.

Through relations support the normal eager projection surface:

.. code-block:: php

   $countries = Country::query()
       ->with('posts')
       ->get();

Nested eager loading continues from the final repository:

.. code-block:: php

   $countries = Country::query()
       ->with('posts.author')
       ->get();

Through Aggregates and Filters
------------------------------

Declared through relations participate in repository aggregate and existence
operations:

.. code-block:: php

   $countries = Country::query()
       ->withCount('posts')
       ->withSum('posts', 'score')
       ->withAvg('posts', 'score')
       ->withMin('posts', 'score')
       ->withMax('posts', 'score')
       ->get();

   $countries = Country::query()
       ->whereHas('posts')
       ->whereRelation('posts', 'published', '=', 1)
       ->get();

DBLayer does not synthesize a mutable ORM relationship object. When a portable
single correlated query is not available, it uses bounded key projection while
preserving repository policy at each repository boundary.

One Of Many
-----------

A many relation may be converted to a deterministic one-of-many projection:

.. code-block:: php

   protected static function relations(): array
   {
       $orders = Relation::hasMany(Order::class, 'user_id');

       return [
           'latest_order' => $orders->latestOfMany(),
           'oldest_order' => $orders->oldestOfMany(),
           'highest_order' => $orders->one()->ofMany('amount', 'max'),
       ];
   }

``latestOfMany()`` and ``oldestOfMany()`` use the related repository primary key
when no column is supplied. A custom column may be supplied explicitly:

.. code-block:: php

   'latest_order' => $orders->latestOfMany('created_at');

``ofMany()`` accepts ``max`` or ``min`` and an optional candidate-selection
scope:

.. code-block:: php

   'largest_paid_order' => $orders->ofMany(
       'amount',
       'max',
       static function (QueryBuilder $query): void {
           $query->where('paid', '=', 1);
       },
   );

The candidate scope is applied before winner selection. DBLayer uses the related
repository primary key as a deterministic tie breaker when the selected column
has equal values.

Advanced Multi-Column One Of Many
---------------------------------

``ofMany()`` also accepts an ordered associative criteria map. Criteria are
compared lexicographically in declaration order:

.. code-block:: php

   'current_price' => $prices->ofMany(
       [
           'published_at' => 'max',
           'id' => 'max',
       ],
       static function (QueryBuilder $query): void {
           $query->where('published_at', '<', $now);
       },
   );

The example first chooses the maximum ``published_at`` candidate and then the
maximum ``id`` among rows tied on that timestamp. Each criterion may use
``max`` or ``min``. If the related primary key is not explicitly present in the
criteria, DBLayer appends it internally using the final criterion direction so
the winner remains deterministic.

The candidate-selection scope is evaluated before the criteria. This is the
explicit mechanism for changing the set of rows eligible to become the winner.

One-of-many relations are valid for normal ``hasMany`` relations, polymorphic
``morphMany`` relations, and through relations.

.. code-block:: php

   'latest_image' => Relation::morphMany(
       Image::class,
       name: 'imageable',
       morph: 'post',
   )->latestOfMany('created_at');

   'latest_post' => Relation::hasManyThrough(
       Post::class,
       User::class,
       firstKey: 'country_id',
       secondKey: 'user_id',
   )->latestOfMany('created_at');

Candidate Scope vs Winner Constraint
------------------------------------

One-of-many deliberately distinguishes candidate selection from later relation
constraints:

- ``ofMany(..., scope)`` changes which rows may become the winner.
- a constraint passed to ``with()``, ``withCount()`` / other aggregate helpers,
  ``whereHas()``, or ``whereRelation()`` is evaluated against the selected
  winner and cannot promote an older/non-winning row.

.. code-block:: php

   'latest_order' => $orders->latestOfMany('created_at');

   $users = User::query()
       ->with([
           'latest_order' => static function (QueryBuilder $query): void {
               $query->where('status', '=', 'paid');
           },
       ])
       ->get();

If the latest order is not ``paid``, ``latest_order`` is ``null`` for that
projection even when an older paid order exists. To choose the latest *paid*
order instead, put the ``paid`` predicate in the ``ofMany()`` candidate scope.

Winner-First Filtering and Aggregates
-------------------------------------

Existence constraints on one-of-many relations are evaluated against the
selected winner, not against every historical related row.

.. code-block:: php

   $users = User::query()
       ->whereRelation('latest_order', 'status', '=', 'paid')
       ->get();

If an older order is ``paid`` but the selected latest order is not, that user
does not match.

One-of-many aggregate projections likewise operate on the selected row only:

.. code-block:: php

   $users = User::query()
       ->withCount('latest_order')
       ->withSum('latest_order', 'amount')
       ->get();

The count is therefore ``0`` or ``1`` and other aggregate projections use the
selected row value. A constrained aggregate filters the selected winner; it does
not select a replacement historical row.

Narrow Projections
------------------

One-of-many and through relations may narrow final related columns with
``select()``:

.. code-block:: php

   'latest_order' => $orders
       ->latestOfMany('created_at')
       ->select(['status', 'amount']);

DBLayer automatically selects relation keys, every one-of-many ordering column,
and the primary-key tie breaker internally when required. Those internal columns
are removed from the final explicitly narrowed relation payload unless the
caller selected them.

Composite and Nested Relations
------------------------------

Declare the paired columns of a direct relation in matching order.

.. code-block:: php

   'items' => Relation::hasMany(Item::class, 'invoice_number', 'invoice_number')
       ->onKeys(
           ['tenant_id', 'invoice_number'],
           ['tenant_id', 'invoice_number'],
       );

Every pair participates in eager loading, aggregate grouping, and
same-connection existence checks. A missing component has no match.

Dotted paths work in ``whereHas()``, ``whereDoesntHave()``, and
``whereRelation()`` through direct same-connection relations. The constraint
applies at the leaf. Nested aggregates over direct same-connection paths
group the leaf rows by the starting parent's relationship key.

.. code-block:: php

   $invoices = Invoice::query()
       ->whereHas('items.adjustments')
       ->withCount('items.adjustments')
       ->withSum('items.adjustments', 'amount')
       ->get();

Filtered Pivots
---------------

``wherePivot()`` fixes a pivot column to a bound equality value for relation
reads and writes. ``orderByPivot()`` orders each parent's eager-loaded
matches. Define the exposed pivot columns with ``withPivot()``.

.. code-block:: php

   'labels' => Relation::belongsToMany(Label::class, 'invoice_labels', 'invoice_id', 'label_id')
       ->wherePivot('tenant_id', $configuredTenant)
       ->withPivot('rank_score')
       ->orderByPivot('rank_score');

   Invoice::query()->attach('labels', $invoiceId, $labelId, ['rank_score' => 1]);
   Invoice::query()->updatePivot('labels', $invoiceId, $labelId, ['rank_score' => 2]);
   Invoice::query()->sync('labels', $invoiceId, [$labelId => ['rank_score' => 3]]);
   Invoice::query()->detach('labels', $invoiceId, $labelId);

Pivot writes require both repositories on the same connection, single
primary keys for both endpoints, and a native unique key covering both
endpoints and any fixed pivot columns. The writer checks both endpoints'
visibility within the transaction. A repository tenant also requires a
matching fixed pivot value and related tenant. Pivot key and filter columns
are reserved. Only columns declared by ``withPivot()`` accept caller
attributes.

``sync()`` returns counts for attached, detached, and updated links. It
reconciles at most 500 current and 500 requested links within the declared
pivot scope. Any failure rolls back the whole synchronization.

Performance Boundary
--------------------

Repository relations are designed to remain bounded and predictable:

- no lazy N+1 relation access
- repository policies remain active on intermediate/final repositories
- large key sets are processed using connection-safe batch sizes
- direct and pivot existence checks use correlated ``EXISTS`` on the same
  connection when the relation semantics permit it
- through, cross-connection, polymorphic, and one-of-many fallbacks use bounded
  key projection rather than pretending to be a cross-database ORM join
- arbitrary nested aggregate/filter dot paths are intentionally not expanded;
  nested eager loading is the explicit multi-hop graph mechanism
