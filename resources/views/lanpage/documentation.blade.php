<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>dARK Documentation</title>
    <style>
        body { max-width: 46rem; margin: auto; padding: 1.5rem; color: #233344; font: 1rem/1.6 system-ui, sans-serif; }
        a { color: #075e88; }
        nav { display: flex; flex-wrap: wrap; gap: .5rem 1.5rem; }
        h1, h2 { line-height: 1.25; }
        h2 { margin-top: 2rem; border-top: 1px solid #ccd6dd; padding-top: 1rem; }
        figure { margin: 1rem 0; }
        img { max-width: 100%; height: auto; }
        figcaption { font-size: .9rem; }
        dt { font-weight: bold; }
        dd { margin: 0 0 .75rem; }
        code { overflow-wrap: anywhere; }
    </style>
</head>
<body>
<header>
    <a href="{{ route('login') }}">Sign in to the Dashboard</a>
    <h1>dARK Documentation</h1>
    <nav aria-label="On this page">
        <a href="#ark">ARK identifiers</a>
        <a href="#resolver">Read metadata</a>
        <a href="#publication">Check publication</a>
        <a href="#workers">Monitor workers</a>
        <a href="#access">Access</a>
    </nav>
</header>
<main>
    <h2 id="ark">ARK identifiers</h2>
    <p>An Archival Resource Key (ARK) identifies a resource even when its location changes.
        The Resolver looks up the current destination when you open an ARK link.</p>
    <figure>
        <img src="{{ asset('frontEnd/images/ark-type.png') }}"
             alt="Example ARK with NAAN 80033 and a name divided into shoulder, blade and tip">
        <figcaption>The Name Assigning Authority Number (NAAN) identifies the namespace.
            The shoulder is a prefix within the assigned name. Naming conventions vary by authority.</figcaption>
    </figure>
    <p>In dARK, an authority needs permission to publish under a NAAN.
        Creating a NAAN in the Dashboard only adds it to the local registry.
        An administrator must also authorize the authority on chain.</p>

    <h2 id="resolver">Read metadata</h2>
    <p>Append one of these queries to an ARK link on the Resolver.
        Use the link without a query to follow the current destination.</p>
    <dl>
        <dt><code>?info</code></dt>
        <dd>Read the public fields of the current Level 1 (L1) record as JSON.</dd>
        <dt><code>?metadata</code></dt>
        <dd>Request the configured default format, initially OAI Dublin Core.
            If conversion is unavailable, the Resolver redirects to the original.</dd>
        <dt><code>?metadata=oai_dc&amp;view=source</code></dt>
        <dd>Read generated Dublin Core XML with tags and indentation visible in a browser.</dd>
        <dt><code>?metadata=original</code></dt>
        <dd>Retrieve the exact deposited Level 2 (L2) bytes referenced by the current L1 record.</dd>
    </dl>

    <h2 id="publication">Check publication</h2>
    <p>Home shows the on-chain count. Choose <strong>See ARKs</strong> to open
        <strong>Published ARKs</strong> and inspect up to five recent creation events.
        The owner, destination and L1 content identifier (CID) describe the record at creation.
        <strong>Original L2</strong> reads the current record, which may have changed.</p>
    <p>An empty list means no creation events were found in the blocks scanned.
        If the list is unavailable, retry the read before drawing conclusions about publication.</p>

    <h2 id="workers">Monitor workers</h2>
    <p>Open <strong>Operations → Workers</strong> to check Minter processing.</p>
    <dl>
        <dt>Metadata</dt>
        <dd>Prepares and stores the deposited metadata and its L1 record.</dd>
        <dt>Replication</dt>
        <dd>Checks the copies needed for publication and continues checking the durability
            target after publication. A pending check alone cannot tell you whether a copy is missing.</dd>
        <dt>Chain</dt>
        <dd>Submits eligible updates and checks transaction results.</dd>
    </dl>
    <p>If Home shows <strong>Not checked</strong> under permanent failures, select
        <strong>Check workers</strong> to request a current count.
        <strong>dARK Liveness</strong> checks service responses without minting an ARK.</p>

    <h2 id="access">Access</h2>
    <p>Ask an administrator for a Dashboard account. Viewers can inspect published ARKs
        and aggregate health. Operators can also manage local NAANs and inspect worker failures.
        Administrators manage users, authorities, on-chain permissions, funds and PID transfers.</p>
</main>
</body>
</html>
