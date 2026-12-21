<?php

declare(strict_types=1);

namespace OpenSendForm\Update;

/**
 * The ed25519 public keys (base64) this installation trusts to sign releases.
 *
 * Maintained by bin/release-keygen.php, which puts a new key first and keeps
 * the existing ones, so releases signed with the old key stay valid during a
 * rotation. Remove a key by hand to stop trusting it. Public keys only: the
 * secret half never enters the repository.
 */
final class ReleaseKeys
{
    /** @var list<string> */
    public const TRUSTED = [
        'coE5ilP94MLB92c7KCL3byUl1MapLCQnrBVGMbxxvGI=',
    ];
}
