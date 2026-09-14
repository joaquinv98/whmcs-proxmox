# Public source publication

Module changes must be reviewed for internal information before publication.
Include the runtime, tests, generic installation instructions and dependency
licenses needed to maintain the project.

Exclude credentials, private keys, customer and service records, internal
hostnames/IP mappings, deployment paths, production catalog/pricing details,
backups and operational incident reports. Use reserved example domains,
documentation addresses and clearly synthetic test data. Generate test private
keys locally instead of committing them.

Review every new commit reachable from the public branch, including filenames,
commit messages and earlier file versions. Removing information in a later
commit does not remove it from history. When private development history contains
internal data, prepare a curated change on top of the already public branch;
do not merge or push the private history or its tags.

Run the PHP and gateway suites, inspect the complete staged diff, and check
vendored assets against their manifests before publication. Publish the reviewed
source to the public repository and the private source mirror using explicit
branch refs, then verify the remote commit hashes. Preserve unrelated work and
existing public history. Publishing source does not deploy it to an installation.
