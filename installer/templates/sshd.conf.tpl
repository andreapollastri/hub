# Managed by Hub: hub-admin writes this file again on every update.
# Git over SSH, for the user of the addresses only: git clone __SSH_USER__@…:project/repository.git
# Nobody else's access to this server changes.
Match User __SSH_USER__
    AuthorizedKeysFile none
    AuthorizedKeysCommand /usr/local/lib/hub/ssh-keys %t %k
    AuthorizedKeysCommandUser hub
    AuthenticationMethods publickey
    PermitTTY no
    AllowTcpForwarding no
    AllowAgentForwarding no
    X11Forwarding no
    AcceptEnv GIT_PROTOCOL
Match all
