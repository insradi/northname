<?php

namespace Northname\EppWorker\Node;

use RuntimeException;

/**
 * Server couldn't be asked, or its answer can't be trusted (unsigned, wrong signature, not JSON).
 */
final class NodeApiException extends RuntimeException {}
