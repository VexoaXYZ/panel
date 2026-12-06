# OpenBao: from file storage to raft

OpenBao 2.7.0 removed the `file` storage backend ([changelog](https://github.com/openbao/openbao/blob/main/CHANGELOG.md#270), "Remove `file` storage backend support"). The catalog's OpenBao used it on `openbao/openbao:latest`, so a new install stopped at start with `unknown storage type file`. The template now uses integrated storage (raft) with one node, on `openbao/openbao:2.7`. The data is in the same volume as before, in `/openbao/file/raft`.

## Apps you already deployed

A template change doesn't touch them. Each app keeps the files it was deployed with and its data stays in its volume. A redeploy doesn't pull a newer image either, so it keeps running the OpenBao it has.

The panel does offer one, though. Updates checks every container for a newer image on its tag, sees 2.7 on `openbao/openbao:latest` and lists OpenBao with a newer image. **Don't take that update until the app is on raft.** OpenBao 2.7 doesn't start on file storage. The update then fails and puts the old container back, but the machine keeps 2.7 as `latest`, so the app's next deploy starts on 2.7 and stops with `unknown storage type file`.

If someone took it already, and OpenBao stopped or keeps restarting, the data is safe: 2.7 stops before it touches the data. Move the app to raft with the steps below and it starts again.

To move one to raft, on its machine, with `<name>` the app's name:

1. Stop the app from its page.
2. Write a `migrate.hcl`:

    ```hcl
    storage_source "file" {
      path = "/openbao/file"
    }

    storage_destination "raft" {
      path    = "/openbao/file/raft"
      node_id = "openbao"
    }

    cluster_addr = "http://127.0.0.1:8201"
    ```

3. Copy the data into raft, in a one-off container on the app's volume:

    ```sh
    docker run --rm -v serveros-<name>_data:/openbao/file \
      -v "$PWD/migrate.hcl:/migrate.hcl:ro" \
      openbao/openbao:2.7 operator migrate -config=/migrate.hcl
    ```

    It ends with "Success! All of the keys have been migrated." The file data stays next to it, unchanged.

4. Deploy OpenBao from the catalog again with the same name and domain. That replaces its files with the raft ones and keeps its volume.
5. Unseal it with the same unseal keys. The root token, mounts and secrets are as before.

Use the 2.7 image for step 3: OpenBao 2.8.0 will take `file` out of `bao operator migrate`. Keep the node ID and cluster address in `migrate.hcl` as they are, since raft records them and the template's config uses the same ones.

If it was deployed again before step 3, OpenBao comes up new and not initialised. Don't initialise it: stop it and carry on from step 3.

If it was initialised already, step 3 stops with `cluster already has state`. Stop the app, move the new raft folder aside, then do step 3 again:

```sh
docker run --rm -v serveros-<name>_data:/openbao/file --entrypoint sh \
  openbao/openbao:2.7 -c 'mv /openbao/file/raft /openbao/file/raft.unused'
```

Anything written to that new OpenBao stays in `raft.unused` and doesn't come across. The file data is untouched, so the old unseal keys and root token work once it's migrated.

The [`bao operator migrate` docs](https://openbao.org/docs/commands/operator/migrate/) have the rest.
